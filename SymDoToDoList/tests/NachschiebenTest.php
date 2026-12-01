<?php

declare(strict_types=1);

/**
 * Eigene Änderungen gehen von selbst zu Alexa/Bring — mit einem Timer.
 *
 * Vorher erreichte ein in SymDo angelegter Eintrag die Gegenstelle erst beim
 * nächsten Abgleich, und den stieß nur die Gegenstelle an (AlexaList stündlich).
 * Jetzt stellt jedes Speichern den Timer `ExtListPushTimer`; läuft er ab, wird
 * abgeglichen. Das Speichern des Abgleichs selbst darf ihn NICHT stellen.
 *
 *   php SymDoToDoList/tests/NachschiebenTest.php
 */

$stubs = getenv('SYMCON_STUBS') ?: __DIR__ . '/../../../TileVisu-Raum-Titel-Kachel/tests/stubs';
if (!is_file($stubs . '/autoload.php')) {
    fwrite(STDERR, "Symcon-Stubs nicht gefunden unter $stubs — Pfad über SYMCON_STUBS setzen.\n");
    exit(2);
}
require_once $stubs . '/autoload.php';
require_once __DIR__ . '/../../libs/ListSource.php';
require_once __DIR__ . '/../../libs/ExternalListSync.php';

$fehler = 0;
$anzahl = 0;
function pruefe(string $name, mixed $ist, mixed $soll): void
{
    global $fehler, $anzahl;
    $anzahl++;
    $a = json_encode($ist, JSON_UNESCAPED_UNICODE);
    $b = json_encode($soll, JSON_UNESCAPED_UNICODE);
    $ok = $a === $b;
    if (!$ok) {
        $fehler++;
    }
    printf("%-4s %-58s%s\n", $ok ? 'OK' : 'FEHL', $name,
        $ok ? '' : "\n     ist:  $a\n     soll: $b");
}

final class NachschiebeProbe extends IPSModuleStrict
{
    use ExternalListSync;

    public bool $verbunden = true;
    public int $laeufe = 0;
    /** Speichert der simulierte Abgleich selbst (Import)? */
    public bool $importiert = false;

    public function Create(): void
    {
        parent::Create();
        $this->ExtListRegisterPushTimer();
    }

    /** Wie SaveItems() in beiden Listen. */
    public function Speichern(): void
    {
        $this->ExtListSchedulePush();
    }

    public function Timer(): int
    {
        return $this->GetTimerInterval('ExtListPushTimer');
    }

    public function TimerAus(): void
    {
        $this->SetTimerInterval('ExtListPushTimer', 0);
    }

    public function Faellig(): void
    {
        (new ReflectionMethod(self::class, 'ExtListPushDue'))->invoke($this);
    }

    private function ExtListSources(): array
    {
        return $this->verbunden ? [new ListSourceAlexa(1)] : [];
    }

    private function ExtListEnabled(): bool
    {
        return $this->verbunden;
    }

    private function ExtListSyncStep(ListSource $quelle): array
    {
        $this->laeufe++;
        if ($this->importiert) {
            $this->Speichern();
        }
        return ['ok' => true, 'lokal' => 0, 'imported' => 0, 'pushed' => 1, 'completed' => 0,
            'vanished' => 0, 'resolved' => 0, 'removed' => 0, 'reason' => ''];
    }

    private function ExtListAfterChange(): void
    {
    }

    protected function getTime(): int { return time(); }
}

IPS\Kernel::reset();
$p = new NachschiebeProbe(8821);
$p->Create();

pruefe('Nach dem Anlegen ruht der Timer', $p->Timer(), 0);

$p->Speichern();
pruefe('Eigenes Speichern stellt den Timer auf 5 s', $p->Timer(), 5000);

$p->Faellig();
pruefe('Ablauf gleicht genau einmal ab', $p->laeufe, 1);
pruefe('… und schaltet den Timer ab', $p->Timer(), 0);

/* Die Falle: der Abgleich speichert selbst (Import). Ohne den Merker stellte
   er den Timer neu, und der Abgleich liefe alle 5 s im Kreis. */
$p->importiert = true;
$p->laeufe = 0;
$p->Speichern();
$p->Faellig();
pruefe('Speichern IM Abgleich stellt den Timer nicht', $p->Timer(), 0);
pruefe('… es lief ein Abgleich', $p->laeufe, 1);
$p->importiert = false;

/* Nach dem Abgleich gilt der Merker nicht mehr. */
$p->Speichern();
pruefe('Danach stellt eigenes Speichern wieder', $p->Timer(), 5000);
$p->TimerAus();

/* Ohne Gegenstelle kein Timer, also kein Leerlauf bei jedem Speichern. */
$p->verbunden = false;
$p->Speichern();
pruefe('Ohne externe Liste bleibt der Timer aus', $p->Timer(), 0);
$p->verbunden = true;

/* Ein anderer Abgleich hält den Riegel: der Timer versucht es noch einmal. */
$p->laeufe = 0;
IPS_SemaphoreEnter('ExtListSync_8821', 0);
$p->Faellig();
pruefe('Riegel belegt: kein Abgleich', $p->laeufe, 0);
pruefe('… aber der Timer steht wieder', $p->Timer(), 5000);
IPS_SemaphoreLeave('ExtListSync_8821');
$p->Faellig();
pruefe('Danach läuft er', $p->laeufe, 1);
pruefe('… und ruht', $p->Timer(), 0);

printf("\n%d Zusicherungen, %d Abweichung(en).\n", $anzahl, $fehler);
exit($fehler === 0 ? 0 : 1);
