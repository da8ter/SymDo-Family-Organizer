<?php

declare(strict_types=1);

trait ItemStore
{
    private function LoadItems(): array
    {
        $raw = $this->ReadAttributeString('Items');
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return [];
        }
        $items = array_values(array_filter($data, fn($item) => is_array($item)));
        // Normalisierung: notes muss immer String sein — ein einzelnes null
        // (Altbestand eines Bugs) ließ das strikte App-Decoding der gesamten
        // Liste scheitern.
        foreach ($items as &$item) {
            $item['notes'] = (string)($item['notes'] ?? '');
            // Doppelt kodierte Kategorie („Milch & KÃ¤se") heilen — sonst stand
            // der Artikel in einer eigenen, falsch geschriebenen Gruppe.
            if (isset($item['category']) && is_string($item['category'])) {
                $item['category'] = self::DoppeltKodiertHeilen($item['category']);
            }
        }
        unset($item);
        return $items;
    }

    /**
     * „KÃ¤se" → „Käse": UTF-8, das einmal zu viel als ISO-8859-1 gelesen und
     * wieder nach UTF-8 gebracht wurde (24.09.2026 an der SymBox gesehen, in
     * einer Kategorie-Zuordnung und am Artikel). Zurueckgewandelt wird nur,
     * wenn das Ergebnis wieder gueltiges UTF-8 ist und nichts Fremdes mehr
     * enthaelt — ein echtes „Ã" (portugiesisch) bleibt stehen.
     */
    private static function DoppeltKodiertHeilen(string $text): string
    {
        if ($text === '' || !preg_match('/[\x{00C2}\x{00C3}][\x{0080}-\x{00BF}]/u', $text)) {
            return $text;
        }
        $zurueck = @mb_convert_encoding($text, 'ISO-8859-1', 'UTF-8');
        if (!is_string($zurueck) || $zurueck === '' || !mb_check_encoding($zurueck, 'UTF-8')) {
            return $text;
        }
        return $zurueck;
    }

    private function SaveItems(array $Items): void
    {
        // Stand VOR dem Schreiben: die Variable traegt die Zahl der offenen Artikel
        // aus dem letzten Speichern — billiger als die Liste erneut zu laden.
        $offenVorher = (int)@$this->GetValue('ItemCount');

        $this->WriteAttributeString('Items', json_encode(array_values($Items), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $this->UpdateCounts($Items);

        // Einkauf abgeschlossen: der Hinweis galt fuer genau diesen Einkauf. Bewusst
        // am UEBERGANG festgemacht (vorher offen, jetzt keine) und nicht an "Liste
        // leer" — sonst wuerde ein im Voraus gesetzter Hinweis beim naechsten
        // Speichern verschwinden, bevor ueberhaupt eingekauft wurde.
        $offenJetzt = 0;
        foreach ($Items as $item) {
            if (($item['inCart'] ?? false) !== true) {
                $offenJetzt++;
            }
        }
        if ($offenVorher > 0 && $offenJetzt === 0) {
            $this->ClearHint();
        }

        $this->SendState();
        $this->ExtListSchedulePush();
    }

    private function UpdateCounts(array $Items): void
    {
        $itemCount = 0;
        $cartCount = 0;
        foreach ($Items as $item) {
            if ($item['inCart'] === true) {
                $cartCount++;
            } else {
                $itemCount++;
            }
        }
        $this->SetValue('ItemCount', $itemCount);
        $this->SetValue('LastUsed', $cartCount);
    }

    private function SendState(): void
    {
        $this->BumpAppRevision();
        $this->PushCurrentState();
    }

    /**
     * Stand an die eigene Kachel — mit der Bildkarte als Adresse (BuildStatePayload(true)).
     *
     * @param mixed $kachel Was die Kachel mitschickt (`{"hash": …}`); ohne = immer senden.
     */
    private function PushCurrentState(mixed $kachel = null): void
    {
        $daten = KachelStand::MitPruefwert($this->WithSwitcher($this->BuildStatePayload(true), $this->InstanceID));
        if (KachelStand::Kennt($daten['stateHash'], $kachel)) {
            return;
        }
        $this->UpdateVisualizationValue(json_encode($daten, JSON_UNESCAPED_SLASHES));
    }

    private function GenerateItemID(): string
    {
        return bin2hex(random_bytes(8));
    }

    private function IncrementAmount(string $Amount): string
    {
        $amount = trim($Amount);
        if ($amount === '') {
            return '2';
        }
        if (preg_match('/^\d+$/', $amount)) {
            return (string)((int)$amount + 1);
        }
        if (preg_match('/^(\d+)(x)$/i', $amount, $matches)) {
            return (string)((int)$matches[1] + 1) . $matches[2];
        }
        return $amount;
    }

    private function AddItemInternal(string $Name, string $Category, string $Amount, string $Notes = ''): bool
    {
        $name = trim($Name);
        if ($name === '') {
            $this->LogMessage($this->Translate('Invalid item name'), KL_WARNING);
            return false;
        }
        $category = trim($Category);
        if ($category === '') {
            $category = $this->LookupCategory($name);
        }
        $amount = trim($Amount);
        $notes  = trim($Notes);

        $semaphoreKey = 'SL_Items_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($semaphoreKey, 500)) {
            $this->SendDebug('ItemStore', 'Semaphore timeout on AddItem', 0);
            $this->LogMessage($this->Translate('Item operation skipped (concurrent access)'), KL_WARNING);
            return false;
        }
        try {
            $items = $this->LoadItems();
            $nameLower = mb_strtolower($name);
            foreach ($items as &$item) {
                if ($item['inCart'] === false && mb_strtolower($item['name']) === $nameLower) {
                    $item['amount'] = $this->IncrementAmount($item['amount']);
                    // Notiz nur nachtragen, wenn noch keine da ist — eine vorhandene
                    // Bemerkung des Nutzers nicht durch eine neue überschreiben.
                    if ($notes !== '' && trim((string)($item['notes'] ?? '')) === '') {
                        $item['notes'] = $notes;
                    }
                    $this->SaveItems($items);
                    return true;
                }
            }
            unset($item);
            $items[] = [
                'id'       => $this->GenerateItemID(),
                'name'     => $name,
                'category' => $category,
                'amount'   => $amount,
                'notes'    => $notes,
                'inCart'   => false,
                'addedAt'  => time(),
            ];
            $this->SaveItems($items);
            return true;
        } finally {
            IPS_SemaphoreLeave($semaphoreKey);
        }
    }

    private function AddScannedItemInternal(string $Name, string $Category, string $Amount, string $Price, string $ListingId = '', string $ImageUrl = '', string $Notes = ''): bool
    {
        $name = trim($Name);
        if ($name === '') {
            return false;
        }
        $category = trim($Category);
        if ($category === '') {
            $category = $this->LookupCategory($name);
        }
        $amount    = trim($Amount);
        $price     = trim($Price);
        $listingId = trim($ListingId);
        $imageUrl  = trim($ImageUrl);
        $notes     = trim($Notes);

        $semaphoreKey = 'SL_Items_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($semaphoreKey, 500)) {
            $this->SendDebug('ItemStore', 'Semaphore timeout on AddScannedItem', 0);
            return false;
        }
        try {
            $items = $this->LoadItems();
            $nameLower = mb_strtolower($name);
            foreach ($items as &$item) {
                if ($item['inCart'] === false && mb_strtolower($item['name']) === $nameLower) {
                    $item['amount'] = $this->IncrementAmount($item['amount']);
                    if ($price !== '') {
                        $item['price'] = $price;
                    }
                    // Backfill category on duplicate if the stored one is empty
                    if ((trim((string)($item['category'] ?? '')) === '') && $category !== '') {
                        $item['category'] = $category;
                    }
                    if ($listingId !== '') {
                        $item['listingId'] = $listingId;
                        $item['marketItem'] = true;
                    }
                    if ($imageUrl !== '' && empty($item['imageUrl'])) {
                        $item['imageUrl'] = $imageUrl;
                    }
                    if ($notes !== '' && trim((string)($item['notes'] ?? '')) === '') {
                        $item['notes'] = $notes;
                    }
                    $this->SaveItems($items);
                    return true;
                }
            }
            unset($item);
            $newItem = [
                'id'       => $this->GenerateItemID(),
                'name'     => $name,
                'category' => $category,
                'amount'   => $amount,
                'notes'    => $notes,
                'price'    => $price,
                'imageUrl' => $imageUrl,
                'inCart'   => false,
                'addedAt'  => time(),
            ];
            if ($listingId !== '') {
                $newItem['listingId']  = $listingId;
                $newItem['marketItem'] = true;
            }
            $items[] = $newItem;
            $this->SaveItems($items);
            $this->TrackFrequency($name, $category);
            return true;
        } finally {
            IPS_SemaphoreLeave($semaphoreKey);
        }
    }

    private function RemoveItemInternal(string $Name): bool
    {
        $name = trim($Name);
        if ($name === '') {
            return false;
        }
        $semaphoreKey = 'SL_Items_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($semaphoreKey, 500)) {
            $this->SendDebug('ItemStore', 'Semaphore timeout on RemoveItem', 0);
            $this->LogMessage($this->Translate('Item operation skipped (concurrent access)'), KL_WARNING);
            return false;
        }
        try {
            $items = $this->LoadItems();
            $nameLower = mb_strtolower($name);
            foreach ($items as $index => $item) {
                if ($item['inCart'] === false && mb_strtolower($item['name']) === $nameLower) {
                    array_splice($items, $index, 1);
                    $this->SaveItems($items);
                    return true;
                }
            }
            return false;
        } finally {
            IPS_SemaphoreLeave($semaphoreKey);
        }
    }

    private function DeleteItemInternal(string $Id): bool
    {
        $id = trim($Id);
        if ($id === '') {
            return false;
        }
        $semaphoreKey = 'SL_Items_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($semaphoreKey, 500)) {
            $this->SendDebug('ItemStore', 'Semaphore timeout on DeleteItem', 0);
            $this->LogMessage($this->Translate('Item operation skipped (concurrent access)'), KL_WARNING);
            return false;
        }
        try {
            $items = $this->LoadItems();
            $nameLower = null;
            foreach ($items as $item) {
                if ((string)($item['id'] ?? '') === $id) {
                    $nameLower = mb_strtolower(trim((string)($item['name'] ?? '')));
                    break;
                }
            }
            if ($nameLower === null) {
                return false;
            }
            $imWagen = false;
            foreach ($items as $item) {
                if ((string)($item['id'] ?? '') === $id) {
                    $imWagen = ($item['inCart'] ?? false) === true;
                    break;
                }
            }
            /* Eine Zeile aus „Zuletzt benutzt" geht ALLEIN: ein offener Artikel
               gleichen Namens bleibt auf der Liste (Nutzer-Rückmeldung
               21.10.2026 — vorher verschwand er mit). Ein offener Artikel nimmt
               dagegen weiter alle gleichnamigen Zeilen mit, auch die im Wagen. */
            $filtered = array_values(array_filter(
                $items,
                $imWagen
                    ? fn($item) => (string)($item['id'] ?? '') !== $id
                    : fn($item) => mb_strtolower(trim((string)($item['name'] ?? ''))) !== $nameLower
            ));
            if (count($filtered) === count($items)) {
                return false;
            }
            $this->SaveItems($filtered);
            return true;
        } finally {
            IPS_SemaphoreLeave($semaphoreKey);
        }
    }

    private function ClearCartInternal(): void
    {
        $semaphoreKey = 'SL_Items_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($semaphoreKey, 500)) {
            $this->SendDebug('ItemStore', 'Semaphore timeout on ClearCart', 0);
            $this->LogMessage($this->Translate('Item operation skipped (concurrent access)'), KL_WARNING);
            return;
        }
        try {
            $items = $this->LoadItems();
            $filtered = array_values(array_filter($items, fn($item) => $item['inCart'] !== true));
            $this->SaveItems($filtered);
        } finally {
            IPS_SemaphoreLeave($semaphoreKey);
        }
    }

    /**
     * Die Zeilen im Wagen, die einer neu abgehakten weichen: gleicher Name
     * (ohne Groß/Klein und Rand), gleich welche Menge oder Notiz.
     *
     * Vorher wich nur ein Eintrag mit gleicher Menge UND Notiz — „Milch 1",
     * „Milch 2" … standen alle in „Zuletzt benutzt" (Nutzer-Rückmeldung
     * 21.10.2026). Jetzt gewinnt der neueste Kauf mit seiner Menge. Aufgeräumt
     * wird nur dort, wo gerade etwas abgehakt wird; ein Bestand, der schon
     * doppelt steht, bleibt sonst stehen (Nutzerentscheid: nur künftig).
     *
     * @return list<int> Indizes in $items, aufsteigend
     */
    private function CartGleichnamige(array $items, string $name, string $ausserId): array
    {
        $schluessel = mb_strtolower(trim($name));
        $raus = [];
        foreach ($items as $i => $item) {
            if (($item['inCart'] ?? false) === true
                && (string)($item['id'] ?? '') !== $ausserId
                && mb_strtolower(trim((string)($item['name'] ?? ''))) === $schluessel
            ) {
                $raus[] = $i;
            }
        }
        return $raus;
    }

    private function MarkAllDoneInternal(): void
    {
        $semaphoreKey = 'SL_Items_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($semaphoreKey, 500)) {
            $this->SendDebug('ItemStore', 'Semaphore timeout on MarkAllDone', 0);
            $this->LogMessage($this->Translate('Item operation skipped (concurrent access)'), KL_WARNING);
            return;
        }
        try {
            $items = $this->LoadItems();
            $changed = false;
            // Käufe sammeln und EINMAL nach der Schleife wegschreiben — je Artikel
            // zu schreiben träfe das Attribut hier dutzendfach.
            $purchased = [];
            $jetzt = time();
            /** @var array<string,string> $neu Name => id der zuletzt abgehakten Zeile */
            $neu = [];
            foreach ($items as $i => $item) {
                if (($item['inCart'] ?? false) === true) {
                    continue;
                }
                if (!isset($item['boughtAt'])) {
                    $purchased[] = $item;
                }
                $items[$i]['inCart'] = true;
                $items[$i]['boughtAt'] = $jetzt;
                $neu[mb_strtolower(trim((string)($item['name'] ?? '')))] = (string)($item['id'] ?? '');
                $changed = true;
            }
            $this->TrackPurchases($purchased);
            // Je Name bleibt die zuletzt abgehakte Zeile (siehe CartGleichnamige).
            $remove = [];
            foreach ($neu as $name => $behalten) {
                $remove = array_merge($remove, $this->CartGleichnamige($items, $name, $behalten));
            }
            if ($remove) {
                rsort($remove);
                foreach (array_unique($remove) as $i) {
                    array_splice($items, $i, 1);
                }
            }
            if ($changed) {
                $this->SaveItems($items);
            }
        } finally {
            IPS_SemaphoreLeave($semaphoreKey);
        }
    }

    private function ToggleItemCart(string $Id, ?bool $Target = null): bool
    {
        $semaphoreKey = 'SL_Items_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($semaphoreKey, 500)) {
            $this->SendDebug('ItemStore', 'Semaphore timeout on ToggleItemCart', 0);
            $this->LogMessage($this->Translate('Item operation skipped (concurrent access)'), KL_WARNING);
            return false;
        }
        try {
            $items = $this->LoadItems();
            $idx = null;
            foreach ($items as $i => $item) {
                if ($item['id'] === $Id) {
                    $idx = $i;
                    break;
                }
            }
            if ($idx === null) {
                return false;
            }
            $current = (bool)$items[$idx]['inCart'];
            $new = $Target ?? !$current;
            if ($new === $current) {
                // Idempotent no-op: a replayed request with explicit target must
                // not flip the state back.
                return true;
            }
            // Kauf verbuchen, bevor die Zeile ggf. verschwindet. Die Markierung
            // boughtAt sitzt auf der ZEILE, nicht auf dem Übergang: „zurück auf die
            // Liste" ist ein normaler Arbeitsablauf, kein Fehlklick — ohne die
            // Markierung zählte jedes Aus/An erneut. Die Zeile stirbt beim Leeren des
            // Wagens, der nächste Einkauf ist dann eine neue Zeile.
            $purchased = [];
            if ($new && !isset($items[$idx]['boughtAt'])) {
                $purchased[] = $items[$idx];
            }
            $items[$idx]['inCart'] = $new;
            if ($new) {
                $items[$idx]['boughtAt'] = time();
                // Gleichnamige ältere Zeilen im Wagen weichen dieser.
                $alt = $this->CartGleichnamige($items, (string)($items[$idx]['name'] ?? ''), $Id);
                foreach (array_reverse($alt) as $i) {
                    array_splice($items, $i, 1);
                }
            }
            $this->TrackPurchases($purchased);
            // NUR hier lernt die Laden-Reihenfolge: das einzelne Abhaken ist der
            // Gang durch den Markt. MarkAllDone raeumt bloss auf und sagt nichts
            // ueber die Laufwege.
            $this->LadenLernen($purchased, time());
            $this->SaveItems($items);
            return true;
        } finally {
            IPS_SemaphoreLeave($semaphoreKey);
        }
    }

    private function UpdateItemInternal(string $Id, string $Name, string $Amount, string $Notes, string $Category = ''): bool
    {
        $name = trim($Name);
        if ($name === '') {
            $this->LogMessage($this->Translate('Invalid item name'), KL_WARNING);
            return false;
        }
        $semaphoreKey = 'SL_Items_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($semaphoreKey, 500)) {
            $this->SendDebug('ItemStore', 'Semaphore timeout on UpdateItem', 0);
            $this->LogMessage($this->Translate('Item operation skipped (concurrent access)'), KL_WARNING);
            return false;
        }
        try {
            $items = $this->LoadItems();
            foreach ($items as &$item) {
                if ($item['id'] === $Id) {
                    $item['name']   = $name;
                    $item['amount'] = trim($Amount);
                    $item['notes']  = trim($Notes);
                    $cat = trim($Category);
                    if ($cat !== '') {
                        if (!isset($item['category']) || $item['category'] !== $cat) {
                            $this->SaveCategoryOverride($item['name'], $cat);
                        }
                        $item['category'] = $cat;
                    }
                    $this->SaveItems($items);
                    return true;
                }
            }
            return false;
        } finally {
            IPS_SemaphoreLeave($semaphoreKey);
        }
    }
}
