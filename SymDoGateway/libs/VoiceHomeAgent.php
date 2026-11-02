<?php

declare(strict_types=1);

require_once __DIR__ . '/VoiceHomeAgentCalc.php';

/**
 * Geräte über Home Agent (02.11.2026) — die Symcon-Seite.
 *
 * Statt des eigenen Katalogs (VoiceDevices) spricht der Sprachdialog auf
 * Wunsch (VoiceDeviceBackend = 1) mit Home Agent: Freigabeliste, Räume,
 * Aliase und Rückmeldung pflegt dann dessen Formular. Wir reichen seine
 * Werkzeuge get_state, set_state und run_scene durch; davor bleiben unsere
 * Riegel (Einwilligung, Schalterlaubnis des Sprachgeräts, Schaltdeckel,
 * call_id-Sperre).
 *
 * Weg: MCP per Loopback an den eigenen Webserver. Die HAGT_*-Skriptfunktionen
 * taugen nicht — sie kennen keinen Zugang, also weder „Nur abfragen" noch
 * Standardraum. Die Rechte stecken im Token: Hauptzugang für alle, wahlweise
 * ein Kinderzugang mit „Nur abfragen".
 */
trait VoiceHomeAgent
{
    /** Loopback: Home Agent lebt im selben Kernel, 3777 ist der Symcon-Port. */
    private const VOICE_HA_BASIS = 'http://127.0.0.1:3777';
    /* Nach einem 401 so lange keine Anfrage: Home Agent sperrt den Absender
       nach 20 falschen Tokens in 60 s — und der Absender sind wir, 127.0.0.1. */
    private const VOICE_HA_RUHE = 300;

    /** @var array<string,array<string,mixed>> Werkzeugliste je Token, einmal je PHP-Aufruf. */
    private array $voiceHaMemo = [];

    private function VoiceHaAktiv(): bool
    {
        return (int)@IPS_GetProperty($this->InstanceID, 'VoiceDeviceBackend') === 1;
    }

    /** Die gewählte Home-Agent-Instanz, 0 wenn keine oder eine falsche. */
    private function VoiceHaInstanz(int $id = -1): int
    {
        if ($id < 0) {
            $id = (int)@IPS_GetProperty($this->InstanceID, 'VoiceHomeAgentID');
        }
        if ($id <= 0 || !@IPS_InstanceExists($id)) {
            return 0;
        }
        $modul = (string)(IPS_GetInstance($id)['ModuleInfo']['ModuleID'] ?? '');
        return strcasecmp($modul, VoiceHomeAgentCalc::MODUL_GUID) === 0 ? $id : 0;
    }

    /** Kinder bekommen den Kinderzugang, wenn einer eingetragen ist. */
    private function VoiceHaToken(string $userId): string
    {
        if ($this->VoicePersona($userId) === 'child') {
            $kind = trim((string)@IPS_GetProperty($this->InstanceID, 'VoiceHomeAgentTokenKids'));
            if ($kind !== '') {
                return $kind;
            }
        }
        return trim((string)@IPS_GetProperty($this->InstanceID, 'VoiceHomeAgentToken'));
    }

    protected function VoiceHaBasis(): string
    {
        return self::VOICE_HA_BASIS;
    }

    /**
     * Ein JSON-RPC-Aufruf (oder Stapel) an Home Agent.
     *
     * @param array<int|string,mixed> $nutzlast
     * @return array{status:int,json:?array}
     */
    protected function VoiceHaPost(array $nutzlast, string $token, int $instanz = -1): array
    {
        $id = $this->VoiceHaInstanz($instanz);
        if ($id === 0 || $token === '') {
            return ['status' => 0, 'json' => null];
        }
        $ruhe = 'VoiceHaRuhe_' . substr(hash('sha256', $token), 0, 12);
        if ((int)$this->GetBuffer($ruhe) > time()) {
            return ['status' => 401, 'json' => null];
        }
        $ch = curl_init($this->VoiceHaBasis() . '/hook/homeagent/' . $id);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => (string)json_encode($nutzlast, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTP,
            CURLOPT_CONNECTTIMEOUT => 2,
            // set_state wartet bis ~2 s auf die Geräte, mit Gegenlesen länger.
            CURLOPT_TIMEOUT        => 10,
            /* Kein Origin (fremder Origin = 403) und kein X-Forwarded-For (bei
               127.0.0.1 hielte Home Agent dessen Eintrag für den Absender). */
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'Accept: application/json',
                                       'Authorization: Bearer ' . $token],
        ]);
        $body = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if ($status === 401) {
            $this->SetBuffer($ruhe, (string)(time() + self::VOICE_HA_RUHE));
        }
        $json = is_string($body) ? json_decode($body, true) : null;
        return ['status' => $status, 'json' => is_array($json) ? $json : null];
    }

    /**
     * Werkzeuge und Server-Anweisung zu einem Token — EIN Aufruf (Stapel aus
     * initialize und tools/list), gemerkt für den Rest des PHP-Aufrufs: das
     * Prägen braucht beides, für Anweisung und Werkzeugliste.
     *
     * @return array{ok:bool,status:int,werkzeuge:list<array<string,mixed>>,anweisung:string,nurLesen:bool}
     */
    private function VoiceHaListe(string $token, int $instanz = -1): array
    {
        $schluessel = $instanz . '|' . hash('sha256', $token);
        if (isset($this->voiceHaMemo[$schluessel])) {
            return $this->voiceHaMemo[$schluessel];
        }
        $r = $this->VoiceHaPost([
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => [
                'protocolVersion' => '2025-11-25', 'capabilities' => new \stdClass(),
                'clientInfo' => ['name' => 'SymDo', 'version' => '1'],
            ]],
            ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'],
        ], $token, $instanz);
        $antworten = [];
        foreach (is_array($r['json']) && array_is_list($r['json']) ? $r['json'] : [] as $a) {
            if (is_array($a)) {
                $antworten[(int)($a['id'] ?? 0)] = $a;
            }
        }
        $roh = $antworten[2]['result']['tools'] ?? null;
        $werkzeuge = VoiceHomeAgentCalc::Werkzeuge(is_array($roh) ? $roh : []);
        $ok = $r['status'] === 200 && is_array($roh);
        if (!$ok) {
            $this->SendDebug('Voice', 'Home Agent tools/list: HTTP ' . $r['status'], 0);
        }
        return $this->voiceHaMemo[$schluessel] = [
            'ok'        => $ok,
            'status'    => $r['status'],
            'werkzeuge' => $werkzeuge,
            'anweisung' => (string)($antworten[1]['result']['instructions'] ?? ''),
            'nurLesen'  => !in_array('set_state', array_column($werkzeuge, 'name'), true),
        ];
    }

    /**
     * Ein Werkzeugaufruf des Modells. Die Riegel davor sitzen in VoiceRunTool;
     * hier nur noch Schaltdeckel, Raum des Sprachgeräts, Zählung, Protokoll.
     *
     * @param array<string,mixed> $args
     * @param array<string,mixed> $ctx
     * @return array<string,mixed>
     */
    private function VoiceHaAufruf(string $name, array $args, array $ctx): array
    {
        $steuern = (VoiceHomeAgentCalc::WERKZEUGE[$name] ?? 'lesen') === 'steuern';
        if ($steuern && !$this->VoiceGeraeteDeckelOffen()) {
            return $this->VoiceErr('geraete_deckel', $this->Translate('Too many switching commands in a short time — please try again later.'));
        }
        $args = VoiceHomeAgentCalc::MitRaum($args, (string)($ctx['raum'] ?? ''));
        $userId = (string)($ctx['userId'] ?? '');
        $r = $this->VoiceHaPost(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => [
            'name' => $name, 'arguments' => $args === [] ? new \stdClass() : $args,
        ]], $this->VoiceHaToken($userId));
        $a = VoiceHomeAgentCalc::Antwort($r['status'], $r['json']);
        if ($a['code'] !== '') {
            $this->SendDebug('Voice', 'Home Agent ' . $name . ': HTTP ' . $r['status'] . ' ' . $a['code'] . ' ' . $a['text'], 0);
            return $this->VoiceErr($a['code'], $this->VoiceHaFehlerSatz($a['code']));
        }
        if ($steuern && $a['ok']) {
            $this->VoiceGeraeteZaehlen();
            $wer = $this->VoiceNameVon($userId);
            $this->LogMessage(sprintf('SymDo Sprachdialog über Home Agent: %s %s%s', $name,
                (string)json_encode($args, JSON_UNESCAPED_UNICODE), $wer !== '' ? ' von ' . $wer : ''), KL_NOTIFY);
        }
        return VoiceHomeAgentCalc::Sag($a['ok'], $a['text'] !== '' ? $a['text'] : $this->Translate('Done.'));
    }

    private function VoiceHaFehlerSatz(string $code): string
    {
        return match ($code) {
            'homeagent_token'    => $this->Translate('Device control is not set up correctly: Home Agent rejects the access.'),
            'homeagent_gesperrt' => $this->Translate('Device control is locked for a moment — please try again in a minute.'),
            'homeagent_inaktiv'  => $this->Translate('Device control is not active right now.'),
            'nicht_erlaubt'      => $this->Translate('You may only ask about devices, not switch them.'),
            'homeagent_abgelehnt' => $this->Translate('Device control rejected the request.'),
            default              => $this->Translate('Device control is not reachable right now.'),
        };
    }

    /**
     * Knopf „Verbindung prüfen": mit den Werten aus dem Formular, damit auch
     * ein noch nicht übernommenes Token geprüft wird. Leere Felder = gespeichert.
     */
    private function VoiceHaPruefen(string $werteJson): string
    {
        $w = json_decode($werteJson, true);
        $w = is_array($w) ? $w : [];
        $instanz = (int)($w['id'] ?? 0);
        if ($instanz <= 0) {
            $instanz = (int)@IPS_GetProperty($this->InstanceID, 'VoiceHomeAgentID');
        }
        if ($this->VoiceHaInstanz($instanz) === 0) {
            return $this->Translate('Select a Home Agent instance.');
        }
        $zeilen = [];
        foreach (['token' => 'VoiceHomeAgentToken', 'kids' => 'VoiceHomeAgentTokenKids'] as $feld => $property) {
            $token = trim((string)($w[$feld] ?? ''));
            if ($token === '') {
                $token = trim((string)@IPS_GetProperty($this->InstanceID, $property));
            }
            $wer = $feld === 'token' ? $this->Translate('Main access') : $this->Translate('Children\'s access');
            if ($token === '') {
                $zeilen[] = $wer . ': ' . ($feld === 'token' ? $this->Translate('no token') : $this->Translate('not set — children use the main access'));
                continue;
            }
            $l = $this->VoiceHaListe($token, $instanz);
            $zeilen[] = $wer . ': ' . ($l['ok']
                ? sprintf($this->Translate('OK — tools %s'), implode(', ', array_column($l['werkzeuge'], 'name')) ?: '—')
                : $this->VoiceHaFehlerSatz(VoiceHomeAgentCalc::Antwort($l['status'], null)['code']) . ' (HTTP ' . $l['status'] . ')');
        }
        return implode("\n", $zeilen);
    }
}
