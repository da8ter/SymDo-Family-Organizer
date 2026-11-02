<?php

declare(strict_types=1);

require_once __DIR__ . '/libs/OAuthHelper.php';
require_once __DIR__ . '/libs/AppCore.php';
require_once __DIR__ . '/../libs/Belegung.php';
require_once __DIR__ . '/../libs/KachelApp.php';
require_once __DIR__ . '/../libs/Bereiche.php';
require_once __DIR__ . '/../libs/ScanKanal.php';
require_once __DIR__ . '/libs/ScanBridge.php';
require_once __DIR__ . '/libs/AiJobs.php';
require_once __DIR__ . '/libs/MailAnalyseCalc.php';
require_once __DIR__ . '/libs/MailgunSetup.php';
require_once __DIR__ . '/libs/MailScan.php';
require_once __DIR__ . '/libs/MailFetch.php';
require_once __DIR__ . '/libs/Originale.php';
require_once __DIR__ . '/libs/CalendarBridge.php';
require_once __DIR__ . '/libs/Briefing.php';
require_once __DIR__ . '/libs/WebPush.php';
require_once __DIR__ . '/libs/Notes.php';
require_once __DIR__ . '/libs/Homework.php';
require_once __DIR__ . '/libs/NotesMedia.php';
require_once __DIR__ . '/libs/NotesAi.php';
require_once __DIR__ . '/libs/TimetableBridge.php';
require_once __DIR__ . '/libs/TransitBridge.php';
require_once __DIR__ . '/libs/MealPlanBridge.php';
require_once __DIR__ . '/libs/DishImages.php';
require_once __DIR__ . '/libs/Voice.php';
require_once __DIR__ . '/libs/VoiceTools.php';
require_once __DIR__ . '/libs/VoiceResolve.php';
require_once __DIR__ . '/libs/VoiceDevices.php';
require_once __DIR__ . '/libs/VoiceZeitplan.php';
require_once __DIR__ . '/libs/VoiceVerlauf.php';
require_once __DIR__ . '/libs/VoiceHomeAgent.php';
require_once __DIR__ . '/libs/DokuGemein.php';
require_once __DIR__ . '/libs/DokuBau.php';
require_once __DIR__ . '/libs/SymconDoku.php';
require_once __DIR__ . '/libs/EduLesen.php';
require_once __DIR__ . '/libs/EduMaps.php';
require_once __DIR__ . '/libs/EduEinpflegen.php';
require_once __DIR__ . '/libs/EduStore.php';
require_once __DIR__ . '/libs/UntisLesen.php';
require_once __DIR__ . '/libs/WebUntis.php';
require_once __DIR__ . '/libs/MoodleCalc.php';
require_once __DIR__ . '/libs/MoodleLesen.php';
require_once __DIR__ . '/libs/Moodle.php';

/**
 * SymDo Gateway — die zentrale Dienst-Instanz der Listen-Familie.
 *
 * Zwei Aufgaben unter einem Dach:
 *  - Sync: Anmeldedaten und HTTP-Broker für Google Tasks, Microsoft To Do und CalDAV.
 *    Die ToDo-Listen rufen sie direkt als TGW_… auf.
 *  - App (trait AppCore): REST-API, Web-App, Push-Kanal und KI-Analyse für die
 *    iOS- und die Web-App.
 *
 * Die Sync-Seite darf mehrfach existieren (ein Instanzsatz pro Konto), die App-Seite
 * nicht — ihre Hook-Pfade sind fest. Deshalb bedient nur die Instanz mit der
 * niedrigsten ID die App; siehe OwnsAppApi().
 */
class SymDoGateway extends IPSModuleStrict
{
    use OAuthHelper;
    use AppCore;
    use Belegung;
    // Der passive Weg zu den Scanner-Instanzen: Auftraege hin, Ergebnisse zurueck.
    use ScanKanal;
    use ScanBridge;
    // KI-Auftraege: einreihen, abholen, fertigmelden
    use AiJobs;
    use MailScan;
    use MailFetch;
    use Originale;
    use CalendarBridge;
    use Briefing;
    use WebPush;
    use Notes;
    use Homework;
    use NotesMedia;
    use NotesAi;
    use TimetableBridge;
    use TransitBridge;
    use MealPlanBridge;
    use DishImages;
    use Voice;
    use VoiceTools;
    use VoiceResolve;
    use VoiceDevices;
    use VoiceZeitplan;
    use VoiceVerlauf;
    use VoiceHomeAgent;
    /* Handbuch: Gemeinsames, Bau und Leser. Der Bau steht hier nur noch als
       Rueckfall — sobald ein Scanner die Quelle „doku" bedient, laeuft er
       drueben. */
    use DokuGemein;
    use DokuBau;
    use SymconDoku;
    use EduLesen;
    use EduMaps;
    use EduEinpflegen;
    use EduStore;
    use UntisLesen;
    use WebUntis;
    use MoodleLesen;
    use Moodle;

    private const MODULE_GUID = '{E677FE7B-28C9-4124-8B58-8A1FE2657E8D}';

    /** SymDoWebApp — dort stehen die appweiten Bedienelemente der Oberflaeche. */
    private const WEBAPP_MODULE_GUID = '{6703A24A-E9E9-44D3-AB21-27176BF224AA}';

    /** Symcon-Kernmodul „E-Mail, Empfangen (IMAP)" — Quelle der weitergeleiteten Post. */
    private const IMAP_MODULE_GUID = '{CABFCCA1-FBFF-4AB7-B11B-9879E67E152F}';

    /**
     * Appweite Bedienelemente, einmal je PHP-Aufruf aufgeloest. Zwei Felder, weil
     * `null` ein gueltiges Ergebnis ist (keine Web-App-Instanz vorhanden) und sonst
     * bei jedem Aufruf erneut gesucht wuerde.
     */
    private ?array $webAppFlagsCache = null;
    private bool $webAppFlagsResolved = false;

    public function Create(): void
    {
        parent::Create();

        // Google Tasks
        $this->RegisterPropertyString('GoogleClientID', '');
        $this->RegisterPropertyString('GoogleClientSecret', '');
        $this->RegisterAttributeString('GoogleAccessToken', '');
        $this->RegisterAttributeString('GoogleRefreshToken', '');
        $this->RegisterAttributeInteger('GoogleTokenExpires', 0);

        // Microsoft To Do
        $this->RegisterPropertyString('MicrosoftClientID', '');
        $this->RegisterPropertyString('MicrosoftClientSecret', '');
        $this->RegisterPropertyString('MicrosoftTenant', 'common');
        // Zwei Anmeldewege NEBENEINANDER:
        //  'code'   — wie bisher: eigene App-Registrierung, Client Secret, Umleitung
        //             ueber den Hook. Bleibt unveraendert.
        //  'device' — Gerätecode (RFC 8628). Braucht KEIN Secret und KEINE
        //             Umleitungs-URI, weil im ganzen Ablauf keine vorkommt. Genau
        //             daran scheiterte eine mitgelieferte Client-ID bisher: Azure
        //             verlangt jede Umleitungs-URI vorab, und die Connect-Adresse
        //             ist bei jedem Nutzer eine andere.
        $this->RegisterPropertyString('MicrosoftAuthMode', 'code');
        $this->RegisterAttributeString('MicrosoftDeviceFlow', '');
        $this->RegisterAttributeString('MicrosoftAccessToken', '');
        $this->RegisterAttributeString('MicrosoftRefreshToken', '');
        $this->RegisterAttributeInteger('MicrosoftTokenExpires', 0);

        // Throttling back-off windows (A2): "do not call before" timestamps per backend
        $this->RegisterAttributeInteger('GoogleRetryAfter', 0);
        $this->RegisterAttributeInteger('MicrosoftRetryAfter', 0);
        $this->RegisterAttributeInteger('CalDAVRetryAfter', 0);

        /* Wer die App-Schnittstelle fuehrt. Gemerkt, weil die Instanzliste waehrend
           eines Modul-Neuladens kurz leer zurueckkommt — siehe AppApiOwnerID(). */
        $this->RegisterAttributeInteger('AppApiOwner', 0);

        // R5: pending OAuth state parameters (one-time, validated in ProcessHookData)
        $this->RegisterAttributeString('GoogleOAuthState', '');
        $this->RegisterAttributeString('MicrosoftOAuthState', '');

        // CalDAV
        $this->RegisterPropertyString('CalDAVServerURL', '');
        $this->RegisterPropertyString('CalDAVUsername', '');
        $this->RegisterPropertyString('CalDAVPassword', '');

        // OAuth redirect endpoints (volatile, re-registered on every start)
        $this->RegisterHook('todogateway_google');
        $this->RegisterHook('todogateway_microsoft');

        // Die Bedienelemente der Oberflaeche stehen NICHT mehr hier, sondern in der
        // SymDoWebApp-Instanz — dort, wo die Oberflaeche zusammengesetzt wird. Sie
        // gelten appweit fuer alle Listen; das Gateway reicht sie im ApiRouter nur
        // noch an die ausgelieferte Web-App durch.

        // App-Seite
        $this->AppCreate();
        // Aufgaben aus weitergeleiteten E-Mails (eigener Trait, nutzt die KI der App-Seite)
        $this->MailCreate();
        $this->EduCreate();
        // Klassenseiten: der eigene Bestand der Karten (vorher lagen sie in den Notizen)
        $this->EduStoreCreate();
        $this->UntisCreate();
        $this->MoodleCreate();
        // Kalender: Zuordnung, Erinnerungen und ihr Timer
        $this->CalCreateProps();
        // Tagesbriefing: Einstellungen, Ablage und sein Timer
        $this->BriefingCreate();
        // Web Push: Ablage des VAPID-Schluesselpaars
        $this->PushCreate();
        // Notizen: Ablage und die Kategorie der Anhaenge
        $this->NotesCreate();
        $this->HomeworkCreate();
        // Originale der KI-Vorschlaege und die Experteneinstellungen fuer Anhaenge
        $this->OriginaleCreate();
        // KI-Gerichtsbilder der Rezept-Favoritenlisten: Schalter, Warteschlange
        // und ihr Timer
        $this->DishCreate();
        $this->VoiceCreate();
        $this->DokuCreate();
        // Stundenplan: nur der Schalter, ob die App die Karte zeigt
        $this->TimetableCreate();
        // Scan-Kanal: die Zeitgeber der zweiten Spur
        $this->ScanCreate();
        $this->AiJobCreate();
        $this->RegisterAttributeInteger('AiJobSweepMs', -1);
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();

        if (IPS_GetKernelRunlevel() !== KR_READY) {
            $this->RegisterMessage(0, IPS_KERNELSTARTED);
            return;
        }

        if ($this->OwnsAppApi()) {
            // Flüchtig (nicht in der Hook-Liste gespeichert), deshalb bei jedem
            // ApplyChanges erneut: erst hier steht fest, ob diese Instanz die
            // App-API besitzt (OwnsAppApi).
            $this->RegisterHook(self::HOOK_PATH);
            $this->RegisterHook(self::WEBAPP_HOOK_PATH);
            $this->RegisterHook(self::WS_HOOK_PATH);
            $this->RegisterHook(self::PWA_HOOK_PATH);
            $this->AppApplyChanges();
            // Vor den Scans: sie duerfen ab jetzt Auftraege in den Kanal legen.
            $this->ScanApplyChanges();
            $this->AiJobApplyChanges();
            $this->MailApplyChanges();
            $this->EduApplyChanges();
            $this->UntisApplyChanges();
        $this->MoodleApplyChanges();
            $this->CalApplyChanges();
            $this->BriefingApplyChanges();
            $this->PushApplyChanges();
            // Zuletzt: zieht Mitglieder-Ordner nach und braucht dafuer die
            // Kennungen, die AppApplyChanges ueber EnsureUserIDs vergibt.
            $this->NotesApplyChanges();
            $this->OriginaleApplyChanges();
            $this->DishApplyChanges();
            $this->VoiceApplyChanges();
        $this->DokuApplyChanges();
            // Bestand: die Rezeptfoto-Kategorie lag frueher unter der Web-App —
            // sie gehoert unter die Instanz, die sie fuellt. Legt keine an.
            $this->AiRecipePhotoMigrate();
        }
    }

    public function Destroy(): void
    {
        parent::Destroy();
    }

    public function MessageSink(int $TimeStamp, int $SenderID, int $Message, array $Data): void
    {
        if ($Message === IPS_KERNELSTARTED) {
            $this->ApplyChanges();
            return;
        }
        // Zuerst die Postfach-Variablen: sie loesen einen Mail-Lauf aus, nicht das
        // „irgendetwas hat sich geaendert" der Listen.
        if ($this->MailMessageSink($Message, $SenderID)) {
            return;
        }
        $this->AppMessageSink($Message);
    }

    public function RequestAction(string $Ident, mixed $Value): void
    {
        /* Gemessen wird HIER, weil alle Timer des Gateways durch diesen einen
           Einstieg laufen (MailScan, EduScan, UntisScan, MoodleScan, Briefing,
           TTS, Sprache …). Was hier lange dauert, laesst die App warten:
           Symcon fuehrt je Instanz genau eine Sache zur Zeit aus. */
        $start = microtime(true);
        try {
            $this->RequestActionIntern($Ident, $Value);
        } finally {
            $this->Belegung('aktion', $Ident, $start);
        }
    }

    private function RequestActionIntern(string $Ident, mixed $Value): void
    {
        /* Zuerst: der Weckruf eines Scanners soll die kuerzeste Strecke haben.
           Er ist der einzige Einstieg, der von einer FREMDEN Spur kommt. */
        if ($this->ScanRequestAction($Ident, $Value)) {
            return;
        }
        if ($this->AiJobRequestAction($Ident, $Value)) {
            return;
        }
        if ($this->MailRequestAction($Ident, $Value)) {
            return;
        }
        if ($this->OriginaleRequestAction($Ident, $Value)) {
            return;
        }
        if ($this->EduRequestAction($Ident, $Value)) {
            return;
        }
        if ($this->UntisRequestAction($Ident, $Value)) {
            return;
        }
        if ($this->MoodleRequestAction($Ident, $Value)) {
            return;
        }
        if ($this->CalRequestAction($Ident, $Value)) {
            return;
        }
        if ($this->BriefingRequestAction($Ident, $Value)) {
            return;
        }
        if ($this->PushRequestAction($Ident, $Value)) {
            return;
        }
        if ($this->TtsRequestAction($Ident, $Value)) {
            return;
        }
        if ($this->DishRequestAction($Ident, $Value)) {
            return;
        }
        if ($this->VoiceRequestAction($Ident, $Value)) {
            return;
        }
        if ($this->VoiceZeitplanRequestAction($Ident, $Value)) {
            return;
        }
        if ($this->DokuRequestAction($Ident, $Value)) {
            return;
        }
        if ($this->AppRequestAction($Ident, $Value)) {
            return;
        }
        parent::RequestAction($Ident, $Value);
    }


    /**
     * Die App-Seite hängt an festen Hook-Pfaden, kann also nur einmal im System
     * laufen — die Sync-Seite dagegen beliebig oft. Es gewinnt die niedrigste
     * Instanz-ID. Bewusst kein Blick auf den Status einer Geschwister-Instanz: der
     * klebt in Symcon und taugt nicht als Wahrheit.
     */
    private function OwnsAppApi(): bool
    {
        return $this->AppApiOwnerID() === $this->InstanceID;
    }

    /** @return int Instanz, die die App bedient; 0, wenn keine ermittelbar ist. */
    private function AppApiOwnerID(): int
    {
        $ids = @IPS_GetInstanceListByModuleID(self::MODULE_GUID);
        if (is_array($ids) && $ids !== []) {
            sort($ids);
            $besitzer = (int)$ids[0];
            // Nur schreiben, wenn er sich aendert: die Methode laeuft in jedem Hook.
            if ($besitzer !== (int)@$this->ReadAttributeInteger('AppApiOwner')) {
                @$this->WriteAttributeInteger('AppApiOwner', $besitzer);
            }
            return $besitzer;
        }
        /* Leere Liste heisst NICHT „ich bin es nicht": waehrend eines
           Modul-Neuladens kann der Kernel sie kurz leer zurueckgeben. Faellt ein
           ApplyChanges genau in dieses Fenster, wuerden die Hooks nicht wieder
           angemeldet — und die App waere weg („Hook not found"), bis jemand von
           Hand uebernimmt.

           Sich in diesem Fenster selbst zum Besitzer zu erklaeren, war aber falsch:
           bei ZWEI Gateways meldet dann auch das zweite die Hooks auf sich an. Die
           App bekaeme von ihm HTTP 401 — und die iOS-App verwirft bei 401
           ungesendete Offline-Aenderungen. Deshalb der zuletzt GESEHENE Besitzer;
           nur wenn es noch keinen gibt (erster Start), ist es diese Instanz. */
        $gemerkt = (int)@$this->ReadAttributeInteger('AppApiOwner');
        return $gemerkt > 0 ? $gemerkt : $this->InstanceID;
    }

    protected function ProcessHookData(): void
    {
        // rtrim, weil die Redirect-URI auf einen Schraegstrich endet.
        $uri  = (string)($_SERVER['REQUEST_URI'] ?? '');
        $path = rtrim((string)(parse_url($uri, PHP_URL_PATH) ?? ''), '/');
        if ($path === '/hook/todogateway_google' || $path === '/hook/todogateway_microsoft') {
            $this->ProcessOAuthHookData($path === '/hook/todogateway_google');
            return;
        }
        $this->AppProcessHook();
    }

    public function GetConfigurationForm(): string
    {
        // Ein Netz um den GANZEN Aufbau.
        //
        // Grund, am 22.08.2026 beobachtet: unmittelbar nach dem Neuschreiben der
        // Modul-Dateien ist die Instanz-Schnittstelle fuer eine Anfrage noch nicht
        // gebunden. `Translate()` liefert dann `false` statt einer Zeichenkette —
        // und ein `sprintf(false, …)` ist bei strict_types ein Fatal. Der Nutzer
        // sah statt der Konfiguration eine PHP-Fehlerseite, obwohl ein erneutes
        // Oeffnen genuegt.
        //
        // Einzelne Stellen zu haerten hilft nicht: in diesem Zustand liefert JEDER
        // Uebersetzungsaufruf false, der Fatal wanderte nur zur naechsten Stelle.
        // Deshalb hier, an der einen Stelle, die alle umfasst.
        try {
            return $this->BuildConfigurationForm();
        } catch (Throwable $e) {
            $this->SendDebug('Form', 'Aufbau gescheitert: ' . $e->getMessage(), 0);
            return (string)json_encode(['elements' => [[
                'type'    => 'Label',
                'caption' => "Die Konfiguration konnte gerade nicht aufgebaut werden — "
                    . "das passiert unmittelbar nach einem Modul-Update. Bitte dieses "
                    . "Fenster schliessen und erneut oeffnen.\n\n" . $e->getMessage()
            ]]]);
        }
    }

    private function BuildConfigurationForm(): string
    {
        // form.json traegt die App-Seite. Symcon mergt NICHT: ist
        // GetConfigurationForm ueberschrieben, gewinnt die Methode vollstaendig —
        // die Datei muss also selbst gelesen werden.
        // AppApiOwnerID() liefert immer eine Instanz — im Zweifel diese hier.
        $owner   = $this->AppApiOwnerID();
        $isOwner = ($owner === $this->InstanceID);
        if (!$isOwner) {
            // Zweites Gateway: die App-Panels gehören hier nicht hin. Kopplung, Nutzer
            // und KI wirken ausschließlich auf der bedienenden Instanz — Knöpfe, die
            // hier ins Leere griffen, sind schlimmer als keine.
            $appElements = [[
                'type'    => 'Label',
                'caption' => sprintf(
                    $this->Translate('This instance only works as a sync broker. The app API — pairing, users and AI analysis — runs on instance #%d.'),
                    $owner
                ),
            ]];
        } else {
            $app = json_decode((string)@file_get_contents(__DIR__ . '/form.json'), true);
            $appElements = (is_array($app) && isset($app['elements']) && is_array($app['elements']))
                ? $app['elements']
                : [];
        }

        /* Der Stundenplan-Bereich stand hier und ist in die SymDo Web App
           gewandert, Rubrik „Sichtbare Bereiche". Dort gehoert er hin: was die
           Oberflaeche zeigt, wird an einer Stelle eingestellt, und niemand sucht
           es im Gateway. Das Gateway LIEST die Wahl weiterhin — siehe
           TimetableChoiceMap. */
        $elements = array_merge(
            $appElements,
            [
                $this->GetGoogleFormElements(),
                $this->GetMicrosoftFormElements(),
                $this->GetCalDAVFormElements()
            ],
            $this->GetDonationFormElements()
        );

        // Nur auf der bedienenden Instanz: die Überschreibungen fassen Felder an, die
        // hier gar nicht stehen, und AiPrivacyStorable() prüft mit einer Schreibsonde.
        if ($isOwner) {
            // Muss VOR den Ueberschreibungen passieren: die suchen Felder per Name,
            // und die des Briefings entstehen erst hier.
            //
            // Die Reihenfolge der Aufrufe IST die Reihenfolge im Formular
            // (AppendFormItem haengt hinten an): erst das Briefing, dann die
            // Mailanalyse, dann die Benachrichtigungen. Die Mailanalyse stand
            // vorher auf der obersten Ebene ueber Google/Microsoft — sie gehoert
            // aber in den KI-Bereich, weil sie dessen Schalter und dessen
            // Tagesdeckel gehorcht.
            $this->AppendFormItem($elements, 'AiPanel', $this->GetBriefingPanel());
            $this->AppendFormItem($elements, 'AiPanel', $this->GetMailFormElements());
            $this->AppendFormItem($elements, 'AiPanel', $this->GetExpertenPanel());
            $this->AppendFormItem($elements, 'AiPanel', $this->GetPushPanel());
            $this->AppendFormItem($elements, 'AiPanel', $this->GetDishPanel());
            $this->AppendFormItem($elements, 'AiPanel', $this->GetVoicePanel());
            /* Schule: Klassenseiten und WebUntis stehen zusammen und auf der
               OBERSTEN Ebene. Sie hingen bis zum 10.09.2026 im KI-Bereich, weil
               beide dessen Schalter und dessen Tagesdeckel gehorchen — gesucht
               werden sie aber unter „Schule" und nicht unter „KI". An den
               Riegeln aendert das nichts, nur an der Schublade.

               Die Feldnamen bleiben, also finden UpdateFormField und
               AppFormOverrides ihre Felder weiter: beide suchen ueber den Namen
               und nicht ueber den Weg. Deshalb steht dieser Block auch VOR
               AppFormOverrides. */
            $schule = [
                'type'     => 'ExpansionPanel',
                'name'     => 'SchoolPanel',
                'caption'  => $this->Translate('School'),
                'expanded' => false,
                'items'    => [$this->GetEduPanel(), $this->GetUntisPanel(),
                                $this->GetMoodlePanel()],
            ];
            $stelle = null;
            foreach ($elements as $i => $e) {
                if (is_array($e) && ($e['name'] ?? '') === 'AiPanel') {
                    $stelle = (int)$i;
                    break;
                }
            }
            /* Hinter den KI-Bereich, wo die beiden herkommen. Fehlt der (eine
               fremde form.json, eine andere Rolle der Instanz), haengt „Schule"
               hinten an — ein Panel, das gar nicht erscheint, waere schlimmer
               als eines an unerwarteter Stelle. */
            if ($stelle === null) {
                $elements[] = $schule;
            } else {
                array_splice($elements, $stelle + 1, 0, [$schule]);
            }
            $this->AppFormOverrides($elements);
        }

        return json_encode(['elements' => $elements], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }


    /**
     * Appweite Bedienelemente der Oberflaeche, gelesen aus der SymDoWebApp-Instanz.
     *
     * Sie standen bis zuletzt hier im Gateway. Verschoben, weil die Web-App die
     * Oberflaeche zusammensetzt und die Einstellung dort hingehoert, wo sie wirkt.
     * Das Gateway liefert unter /hook/lists/webapp dieselbe Oberflaeche aus, bezieht
     * den Zustand aber ueber den ApiRouter direkt aus den Listen — deshalb muss es
     * die Flags hier nachtraeglich aufpraegen.
     *
     * Gibt null zurueck, wenn es keine SymDoWebApp-Instanz gibt; dann bleiben die
     * Werte der einzelnen Listen stehen. Bei mehreren Instanzen gewinnt die mit der
     * niedrigsten ID — dieselbe Regel wie bei der bedienenden App-Instanz.
     *
     * @return array<string, bool>|null
     */
    private function ResolveWebAppButtonFlags(): ?array
    {
        if ($this->webAppFlagsResolved) {
            return $this->webAppFlagsCache;
        }
        $this->webAppFlagsResolved = true;

        $ids = @IPS_GetInstanceListByModuleID(self::WEBAPP_MODULE_GUID);
        if (!is_array($ids) || $ids === []) {
            return null;
        }
        sort($ids);
        // IPS_GetConfiguration statt IPS_GetProperty: die Eigenschaften entstehen in
        // Create() der Web-App und existieren erst beim naechsten Kernel-Start; bis
        // dahin liefert das Lesen `false` statt der Vorgabe.
        $cfg = json_decode((string)@IPS_GetConfiguration((int)$ids[0]), true);
        if (!is_array($cfg)) {
            return null;
        }
        $read = static function (string $name, bool $default) use ($cfg): bool {
            return array_key_exists($name, $cfg) ? (bool)$cfg[$name] : $default;
        };
        $this->webAppFlagsCache = [
            'showOverview'      => $read('ShowOverview', true),
            'showMemberBar'     => $read('ShowMemberBar', true),
            'showCreateButton'  => $read('ShowCreateButton', true),
            'showSorting'       => $read('ShowSorting', true),
            'showQuantityBadge' => $read('ShowQuantityBadge', true),
            'showRecurrenceBadge' => $read('ShowRecurrenceBadge', true),
            'showDueBadge'      => $read('ShowDueBadge', true),
            'showNotificationBadge' => $read('ShowNotificationBadge', true),
            'showPriorityBadge' => $read('ShowPriorityBadge', true),
            'showFavoriteHeart' => $read('ShowFavoriteHeart', true),
            'showEditButton'    => $read('ShowRowEditButton', false),
            'showDeleteButton'  => $read('ShowRowDeleteButton', false),
            'showReorderHandle' => $read('ShowReorderHandle', true),
        ];
        return $this->webAppFlagsCache;
    }

    private function GetDonationFormElements(): array
    {
        $formPath = dirname(__DIR__) . '/SymDoToDoOverview/form.json';
        if (!is_readable($formPath)) {
            return [];
        }

        $form = json_decode((string)file_get_contents($formPath), true);
        if (!is_array($form) || !isset($form['elements']) || !is_array($form['elements'])) {
            return [];
        }

        foreach ($form['elements'] as $index => $element) {
            if (!is_array($element)) {
                continue;
            }

            if (($element['name'] ?? '') === 'DonationHeader') {
                return array_slice($form['elements'], max(0, $index - 1));
            }
        }

        return [];
    }

    // ──────────────────────────────────────────────────────────────────────────
    // Google Tasks
    // ──────────────────────────────────────────────────────────────────────────

    private function GoogleSetEncryptedToken(string $Attribute, string $Token): void
    {
        $this->OAuthSetEncryptedToken($Attribute, $Token, 'GKey');
    }

    private function GoogleGetDecryptedToken(string $Attribute): string
    {
        return $this->OAuthGetDecryptedToken($Attribute, 'GKey');
    }

    public function GoogleGetAuthUrl(): string
    {
        $clientId = trim($this->ReadPropertyString('GoogleClientID'));
        if ($clientId === '') {
            return $this->Translate('Please enter Client ID first.');
        }

        $redirectUri = $this->OAuthGetRedirectUri('/hook/todogateway_google/');
        $state = $this->InstanceID . '_' . bin2hex(random_bytes(16));
        // R5: persist for one-time validation in ProcessHookData (login-CSRF protection).
        $this->WriteAttributeString('GoogleOAuthState', json_encode(['state' => $state, 'expires' => time() + 600]));

        $params = [
            'client_id' => $clientId,
            'redirect_uri' => $redirectUri,
            'response_type' => 'code',
            'scope' => 'https://www.googleapis.com/auth/tasks',
            'access_type' => 'offline',
            'prompt' => 'consent',
            'state' => $state
        ];

        return 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query($params);
    }

    private function GoogleHandleCallback(string $Code): bool
    {
        $clientId = trim($this->ReadPropertyString('GoogleClientID'));
        $clientSecret = trim($this->ReadPropertyString('GoogleClientSecret'));
        $redirectUri = $this->OAuthGetRedirectUri('/hook/todogateway_google/');

        if ($clientId === '' || $clientSecret === '' || $Code === '') {
            $this->SendDebug('GoogleTasks', 'HandleCallback: Missing credentials or code', 0);
            return false;
        }

        $postData = [
            'code' => $Code,
            'client_id' => $clientId,
            'client_secret' => $clientSecret,
            'redirect_uri' => $redirectUri,
            'grant_type' => 'authorization_code'
        ];

        return $this->OAuthExchangeToken(
            'https://oauth2.googleapis.com/token',
            $postData, 'GKey',
            'GoogleAccessToken', 'GoogleRefreshToken', 'GoogleTokenExpires',
            'GoogleTasks'
        );
    }

    public function GoogleIsConnected(): bool
    {
        return $this->GoogleGetDecryptedToken('GoogleRefreshToken') !== '';
    }

    /**
     * Die Meldung wird ZURUECKGEGEBEN, nicht ausgegeben — der Knopf schreibt sie
     * mit `echo TGW_GoogleTestConnection($id);`.
     *
     * Grund: Symcon 9.1 betrachtet jeden Funktionsaufruf fuer sich und meldet ein
     * `echo` INNERHALB einer Funktion als Fehler. Bis dahin sah beides gleich aus;
     * ab dann waere aus der Meldung eine Fehlermeldung geworden.
     */
    public function GoogleTestConnection(): string
    {
        if (!$this->GoogleIsConnected()) {
            return $this->Translate('Not connected to Google. Please authorize first.');
        }

        // R18: routed through GoogleApiRequest so the 401-retry and the back-off window
        // apply here too (the raw helper bypassed both).
        $data = $this->GoogleApiRequest('GET', '/tasks/v1/users/@me/lists');
        if ($data === null) {
            return $this->Translate('Connection failed');
        }

        $count = count($data['items'] ?? []);
        return sprintf($this->Translate('Connection successful. Found %d task list(s).'), $count);
    }

    public function GoogleDisconnect(): string
    {
        $this->GoogleSetEncryptedToken('GoogleAccessToken', '');
        $this->GoogleSetEncryptedToken('GoogleRefreshToken', '');
        $this->WriteAttributeInteger('GoogleTokenExpires', 0);
        return $this->Translate('Disconnected from Google.');
    }

    /**
     * Gemessen wird der GANZE Ruf, samt Token-Erneuerung und Weiterleitungen.
     *
     * Er laeuft in der Gateway-Spur und darf bis zu fuenfzehn Sekunden dauern —
     * so lange bedient das Gateway keinen Hook. Bis zum 14.09.2026 stand diese
     * Last in keiner Messung: das Belegungslog kannte nur `hook` und `aktion`,
     * und der Listen-Abgleich versteckte sich dazwischen.
     */
    public function GoogleApiRequest(string $Method, string $Endpoint, mixed $Body = null, array $Headers = []): ?array
    {
        $start = microtime(true);
        try {
            return $this->GoogleApiRequestIntern($Method, $Endpoint, $Body, $Headers);
        } finally {
            $this->Belegung('api', 'google ' . $Method, $start);
        }
    }

    private function GoogleApiRequestIntern(string $Method, string $Endpoint, mixed $Body = null, array $Headers = []): ?array
    {
        $url = 'https://tasks.googleapis.com' . $Endpoint;
        $meta = $this->OAuthAuthorizedRequest(
            $Method, $url, $Body,
            'GKey', 'GoogleAccessToken', 'GoogleRefreshToken', 'GoogleTokenExpires',
            'https://oauth2.googleapis.com/token',
            trim($this->ReadPropertyString('GoogleClientID')),
            trim($this->ReadPropertyString('GoogleClientSecret')),
            'GoogleTasks', '', $Headers, 'GoogleRetryAfter'
        );
        if ($meta === null) {
            return null;
        }

        $response = (string)($meta['body'] ?? '');
        $data = json_decode($response, true);
        if (!is_array($data)) {
            $this->SendDebug('GoogleTasks', 'Invalid JSON response', 0);
            return null;
        }

        if (isset($data['error'])) {
            $this->SendDebug('GoogleTasks', 'API error: ' . json_encode($data['error']), 0);
            return null;
        }

        return $data;
    }

    /**
     * Perform a request and return only the HTTP status code (0 on transport failure / active
     * back-off). Used by the delete path so a 412 (concurrent server edit) can be distinguished
     * from a transient failure instead of being retried forever with a stale ETag.
     */
    public function GoogleApiStatus(string $Method, string $Endpoint, mixed $Body = null, array $Headers = []): int
    {
        $url = (strncmp($Endpoint, 'https://', 8) === 0 || strncmp($Endpoint, 'http://', 7) === 0)
            ? $Endpoint
            : 'https://tasks.googleapis.com' . $Endpoint;
        $meta = $this->OAuthAuthorizedRequest(
            $Method, $url, $Body,
            'GKey', 'GoogleAccessToken', 'GoogleRefreshToken', 'GoogleTokenExpires',
            'https://oauth2.googleapis.com/token',
            trim($this->ReadPropertyString('GoogleClientID')),
            trim($this->ReadPropertyString('GoogleClientSecret')),
            'GoogleTasks', '', $Headers, 'GoogleRetryAfter'
        );
        return $meta === null ? 0 : (int)($meta['status'] ?? 0);
    }

    // ──────────────────────────────────────────────────────────────────────────
    // Microsoft To Do
    // ──────────────────────────────────────────────────────────────────────────

    private function MicrosoftGetTenant(): string
    {
        $tenant = trim($this->ReadPropertyString('MicrosoftTenant'));
        return $tenant === '' ? 'common' : $tenant;
    }

    private function MicrosoftSetEncryptedToken(string $Attribute, string $Token): void
    {
        $this->OAuthSetEncryptedToken($Attribute, $Token, 'MKey');
    }

    private function MicrosoftGetDecryptedToken(string $Attribute): string
    {
        return $this->OAuthGetDecryptedToken($Attribute, 'MKey');
    }

    public function MicrosoftGetAuthUrl(): string
    {
        $clientId = trim($this->ReadPropertyString('MicrosoftClientID'));
        if ($clientId === '') {
            return $this->Translate('Please enter Client ID first.');
        }

        $tenant = $this->MicrosoftGetTenant();
        $redirectUri = $this->OAuthGetRedirectUri('/hook/todogateway_microsoft/');
        $state = $this->InstanceID . '_' . bin2hex(random_bytes(16));
        // R5: persist for one-time validation in ProcessHookData (login-CSRF protection).
        $this->WriteAttributeString('MicrosoftOAuthState', json_encode(['state' => $state, 'expires' => time() + 600]));

        $params = [
            'client_id' => $clientId,
            'response_type' => 'code',
            'redirect_uri' => $redirectUri,
            'response_mode' => 'query',
            'scope' => 'offline_access Tasks.ReadWrite',
            'state' => $state
        ];

        return 'https://login.microsoftonline.com/' . rawurlencode($tenant) . '/oauth2/v2.0/authorize?' . http_build_query($params);
    }

    /**
     * Gerätecode anfordern (Schritt 1 von 2).
     *
     * Microsofts Doku ist an der entscheidenden Stelle ausdruecklich: mit einem
     * PRIVATEN Konto ueber /common oder /consumers muss man sich auf der
     * Anmeldeseite ein zweites Mal anmelden, weil das Gerät nicht an die Cookies
     * kommt. Sonst gilt derselbe Ablauf wie bei Geschaeftskonten.
     *
     * `verification_uri_complete` gibt es bei Microsoft NICHT — es fuehrt also kein
     * Ein-Klick-Link zum Ziel, der Code muss eingetippt werden.
     */
    public function MicrosoftDeviceStart(): string
    {
        $clientId = trim($this->ReadPropertyString('MicrosoftClientID'));
        if ($clientId === '') {
            return $this->Translate('Please enter Client ID first.');
        }
        $tenant = $this->MicrosoftGetTenant();
        $meta = $this->OAuthHttpRequestMeta(
            'POST',
            'https://login.microsoftonline.com/' . rawurlencode($tenant) . '/oauth2/v2.0/devicecode',
            [],
            ['client_id' => $clientId, 'scope' => 'offline_access Tasks.ReadWrite'],
            false,
            'MicrosoftToDo'
        );
        $daten = is_array($meta) ? json_decode((string)($meta['body'] ?? ''), true) : null;
        if (!is_array($daten) || ($daten['device_code'] ?? '') === '' || ($daten['user_code'] ?? '') === '') {
            // Der haeufigste Fall zuerst: die Registrierung erlaubt keine
            // oeffentlichen Clientflows. Microsoft antwortet dann mit
            // AADSTS7000218 und verlangt ein Secret, das es hier nicht gibt.
            $fehler = is_array($daten) ? (string)($daten['error_description'] ?? $daten['error'] ?? '') : '';
            $this->SendDebug('MicrosoftToDo', 'Gerätecode abgelehnt: ' . $fehler, 0);
            return $this->Translate('Requesting the device code failed.') . ' ' . mb_substr($fehler, 0, 300);
        }
        $this->WriteAttributeString('MicrosoftDeviceFlow', json_encode([
            'code'     => (string)$daten['device_code'],
            'expires'  => time() + max(60, (int)($daten['expires_in'] ?? 900)),
            'interval' => max(1, (int)($daten['interval'] ?? 5)),
        ]));
        return sprintf(
            $this->Translate('Open %s and enter this code: %s — then click "Complete sign-in" here.'),
            (string)($daten['verification_uri'] ?? 'https://microsoft.com/devicelogin'),
            (string)$daten['user_code']
        );
    }

    /**
     * Anmeldung abschliessen (Schritt 2 von 2).
     *
     * Bewusst ohne Timer: ein neu registrierter Timer existiert vor dem naechsten
     * Kernel-Neustart nicht und warnt beim Setzen in die Ausgabe. Ein zweiter
     * Knopfdruck ist ehrlicher als ein Wartebalken, der beim ersten Mal nicht
     * laeuft — der Nutzer steht ohnehin im Formular.
     */
    public function MicrosoftDeviceFinish(): string
    {
        $clientId = trim($this->ReadPropertyString('MicrosoftClientID'));
        $stand = json_decode((string)@$this->ReadAttributeString('MicrosoftDeviceFlow'), true);
        if (!is_array($stand) || ($stand['code'] ?? '') === '') {
            return $this->Translate('No sign-in running — request a device code first.');
        }
        if (time() > (int)($stand['expires'] ?? 0)) {
            $this->WriteAttributeString('MicrosoftDeviceFlow', '');
            return $this->Translate('The device code has expired. Please request a new one.');
        }
        $meta = $this->OAuthHttpRequestMeta(
            'POST',
            'https://login.microsoftonline.com/' . rawurlencode($this->MicrosoftGetTenant()) . '/oauth2/v2.0/token',
            [],
            [
                'grant_type'  => 'urn:ietf:params:oauth:grant-type:device_code',
                'client_id'   => $clientId,
                'device_code' => (string)$stand['code'],
            ],
            false,
            'MicrosoftToDo'
        );
        $daten = is_array($meta) ? json_decode((string)($meta['body'] ?? ''), true) : null;
        if (!is_array($daten)) {
            return $this->Translate('Connection failed');
        }
        // Die vier dokumentierten Zwischenstaende. „pending" ist der NORMALFALL,
        // solange der Nutzer noch tippt — er darf nicht wie ein Fehler aussehen.
        $fehler = (string)($daten['error'] ?? '');
        // „slow_down" gehoert zu „pending": RFC 8628 schickt es, wenn zu schnell
        // nachgefragt wird. Der Vorgang ist intakt — der Stand darf NICHT geleert
        // werden, sonst kostet ein doppelter Knopfdruck den ganzen Gerätecode.
        if ($fehler === 'authorization_pending' || $fehler === 'slow_down') {
            return $this->Translate('Not confirmed yet — finish the sign-in in the browser, then click again.');
        }
        // „access_denied" ist die Absage des Nutzers am Anmeldebildschirm; RFC 8628
        // nennt sie so, Microsoft schickt daneben auch „authorization_declined".
        if ($fehler === 'authorization_declined' || $fehler === 'access_denied') {
            $this->WriteAttributeString('MicrosoftDeviceFlow', '');
            return $this->Translate('Sign-in was declined.');
        }
        if ($fehler === 'expired_token') {
            $this->WriteAttributeString('MicrosoftDeviceFlow', '');
            return $this->Translate('The device code has expired. Please request a new one.');
        }
        if ($fehler === 'bad_verification_code') {
            $this->WriteAttributeString('MicrosoftDeviceFlow', '');
            return $this->Translate('The device code was not recognized. Please request a new one.');
        }
        if (($daten['access_token'] ?? '') === '') {
            $this->SendDebug('MicrosoftToDo', 'Gerätecode-Token unbrauchbar: ' . mb_substr((string)($meta['body'] ?? ''), 0, 300), 0);
            return $this->Translate('Connection failed');
        }
        // Ab hier derselbe Speicherweg wie beim Umleitungs-Verfahren, mit demselben
        // Schluesselvorsatz, damit beide Wege dieselben Attribute benutzen und der
        // Rest des Moduls nichts merkt. Zur Ablage siehe OAuthSetEncryptedToken:
        // sie VERSCHLEIERT (XOR mit einem aus der Instanz-ID abgeleiteten Vorsatz),
        // sie verschluesselt nicht — wer settings.json lesen kann, rechnet das
        // zurueck. Auf mehr als Sichtschutz darf sich hier nichts verlassen.
        $this->OAuthSetEncryptedToken('MicrosoftAccessToken', (string)$daten['access_token'], 'MKey');
        $this->WriteAttributeInteger('MicrosoftTokenExpires', time() + max(60, (int)($daten['expires_in'] ?? 3600)) - 60);
        $this->WriteAttributeString('MicrosoftDeviceFlow', '');
        if (($daten['refresh_token'] ?? '') === '') {
            // Ohne Auffrischungs-Token endet der Zugriff in einer Stunde, und
            // MicrosoftIsConnected() prueft genau dieses Token — der Knopf duerfte
            // also keinen Erfolg melden, waehrend das Statuslabel „Nicht verbunden"
            // sagt. Ursache ist praktisch immer ein fehlendes offline_access.
            $this->SendDebug('MicrosoftToDo', 'Gerätecode: kein refresh_token in der Antwort', 0);
            return $this->Translate('Signed in, but without lasting access (offline_access is missing in the app registration).');
        }
        $this->OAuthSetEncryptedToken('MicrosoftRefreshToken', (string)$daten['refresh_token'], 'MKey');
        $this->SendDebug('MicrosoftToDo', 'Gerätecode: Anmeldung erfolgreich', 0);
        return $this->Translate('Connected to Microsoft.');
    }

    private function MicrosoftHandleCallback(string $Code): bool
    {
        $clientId = trim($this->ReadPropertyString('MicrosoftClientID'));
        $clientSecret = trim($this->ReadPropertyString('MicrosoftClientSecret'));
        $tenant = $this->MicrosoftGetTenant();
        $redirectUri = $this->OAuthGetRedirectUri('/hook/todogateway_microsoft/');

        if ($clientId === '' || $clientSecret === '' || $Code === '') {
            $this->SendDebug('MicrosoftToDo', 'HandleCallback: Missing credentials or code', 0);
            return false;
        }

        $postData = [
            'client_id' => $clientId,
            'client_secret' => $clientSecret,
            'code' => $Code,
            'redirect_uri' => $redirectUri,
            'grant_type' => 'authorization_code',
            'scope' => 'offline_access Tasks.ReadWrite'
        ];

        return $this->OAuthExchangeToken(
            'https://login.microsoftonline.com/' . rawurlencode($tenant) . '/oauth2/v2.0/token',
            $postData, 'MKey',
            'MicrosoftAccessToken', 'MicrosoftRefreshToken', 'MicrosoftTokenExpires',
            'MicrosoftToDo'
        );
    }

    public function MicrosoftIsConnected(): bool
    {
        return $this->MicrosoftGetDecryptedToken('MicrosoftRefreshToken') !== '';
    }

    /** Meldung als RUECKGABE — siehe GoogleTestConnection. */
    public function MicrosoftTestConnection(): string
    {
        if (!$this->MicrosoftIsConnected()) {
            return $this->Translate('Not connected to Microsoft. Please authorize first.');
        }

        // R18: routed through MicrosoftApiRequest so the 401-retry and the back-off window
        // apply here too (the raw helper bypassed both).
        $data = $this->MicrosoftApiRequest('GET', '/me/todo/lists');
        if ($data === null) {
            return $this->Translate('Connection failed');
        }

        $count = count($data['value'] ?? []);
        return sprintf($this->Translate('Connection successful. Found %d list(s).'), $count);
    }

    public function MicrosoftDisconnect(): string
    {
        $this->MicrosoftSetEncryptedToken('MicrosoftAccessToken', '');
        $this->MicrosoftSetEncryptedToken('MicrosoftRefreshToken', '');
        $this->WriteAttributeInteger('MicrosoftTokenExpires', 0);
        // Auch einen offenen Gerätecode wegraeumen: er bleibt sonst bis zu 15 Minuten
        // gueltig, und ein Druck auf „Anmeldung abschliessen" wuerde das gerade
        // getrennte Konto wieder verbinden.
        @$this->WriteAttributeString('MicrosoftDeviceFlow', '');
        return $this->Translate('Disconnected from Microsoft.');
    }

    /**
     * Gemessen wird der GANZE Ruf, samt Token-Erneuerung und Weiterleitungen.
     *
     * Er laeuft in der Gateway-Spur und darf bis zu fuenfzehn Sekunden dauern —
     * so lange bedient das Gateway keinen Hook. Bis zum 14.09.2026 stand diese
     * Last in keiner Messung: das Belegungslog kannte nur `hook` und `aktion`,
     * und der Listen-Abgleich versteckte sich dazwischen.
     */
    public function MicrosoftApiRequest(string $Method, string $Endpoint, mixed $Body = null, array $Headers = []): ?array
    {
        $start = microtime(true);
        try {
            return $this->MicrosoftApiRequestIntern($Method, $Endpoint, $Body, $Headers);
        } finally {
            $this->Belegung('api', 'microsoft ' . $Method, $start);
        }
    }

    private function MicrosoftApiRequestIntern(string $Method, string $Endpoint, mixed $Body = null, array $Headers = []): ?array
    {
        $tenant = $this->MicrosoftGetTenant();
        // Follow opaque absolute Graph URLs (@odata.nextLink / @odata.deltaLink) verbatim;
        // otherwise treat $Endpoint as a path relative to the v1.0 base.
        $url = (strncmp($Endpoint, 'https://', 8) === 0 || strncmp($Endpoint, 'http://', 7) === 0)
            ? $Endpoint
            : 'https://graph.microsoft.com/v1.0' . $Endpoint;
        $meta = $this->OAuthAuthorizedRequest(
            $Method, $url, $Body,
            'MKey', 'MicrosoftAccessToken', 'MicrosoftRefreshToken', 'MicrosoftTokenExpires',
            'https://login.microsoftonline.com/' . rawurlencode($tenant) . '/oauth2/v2.0/token',
            trim($this->ReadPropertyString('MicrosoftClientID')),
            trim($this->ReadPropertyString('MicrosoftClientSecret')),
            'MicrosoftToDo',
            'offline_access Tasks.ReadWrite', $Headers, 'MicrosoftRetryAfter'
        );
        if ($meta === null) {
            return null;
        }

        $response = (string)($meta['body'] ?? '');
        if (trim($response) === '') {
            return [];
        }

        $data = json_decode($response, true);
        if (!is_array($data)) {
            $this->SendDebug('MicrosoftToDo', 'Invalid JSON response', 0);
            return null;
        }

        if (isset($data['error'])) {
            $this->SendDebug('MicrosoftToDo', 'API error: ' . json_encode($data['error']), 0);
            return null;
        }

        return $data;
    }

    public function MicrosoftApiStatus(string $Method, string $Endpoint, mixed $Body = null, array $Headers = []): int
    {
        $tenant = $this->MicrosoftGetTenant();
        $url = (strncmp($Endpoint, 'https://', 8) === 0 || strncmp($Endpoint, 'http://', 7) === 0)
            ? $Endpoint
            : 'https://graph.microsoft.com/v1.0' . $Endpoint;
        $meta = $this->OAuthAuthorizedRequest(
            $Method, $url, $Body,
            'MKey', 'MicrosoftAccessToken', 'MicrosoftRefreshToken', 'MicrosoftTokenExpires',
            'https://login.microsoftonline.com/' . rawurlencode($tenant) . '/oauth2/v2.0/token',
            trim($this->ReadPropertyString('MicrosoftClientID')),
            trim($this->ReadPropertyString('MicrosoftClientSecret')),
            'MicrosoftToDo',
            'offline_access Tasks.ReadWrite', $Headers, 'MicrosoftRetryAfter'
        );
        return $meta === null ? 0 : (int)($meta['status'] ?? 0);
    }

    // ──────────────────────────────────────────────────────────────────────────
    // CalDAV
    // ──────────────────────────────────────────────────────────────────────────

    public function CalDAVGetCredentials(): array
    {
        return [
            'url' => trim($this->ReadPropertyString('CalDAVServerURL')),
            'user' => trim($this->ReadPropertyString('CalDAVUsername')),
            'pass' => trim($this->ReadPropertyString('CalDAVPassword'))
        ];
    }

    /** Meldung als RUECKGABE — siehe GoogleTestConnection. */
    public function CalDAVTestConnection(): string
    {
        $creds = $this->CalDAVGetCredentials();
        if ($creds['url'] === '' || $creds['user'] === '' || $creds['pass'] === '') {
            return $this->Translate('Please fill in server URL, username and password.');
        }

        $testUrl = rtrim($creds['url'], '/') . '/';
        $res = $this->CalDAVRequest(
            'PROPFIND',
            $testUrl,
            $creds['user'],
            $creds['pass'],
            [
                'Depth: 0',
                'Content-Type: application/xml; charset=utf-8'
            ],
            '<?xml version="1.0" encoding="utf-8"?><d:propfind xmlns:d="DAV:"><d:prop><d:current-user-principal/></d:prop></d:propfind>',
            10
        );

        $statusCode = (int)($res['status'] ?? 0);
        if ($statusCode === 0) {
            return $this->Translate('Connection failed');
        }
        if ($statusCode === 207 || $statusCode === 200) {
            return $this->Translate('Connection successful');
        }
        if ($statusCode === 401) {
            return $this->Translate('Authentication failed');
        }

        return $this->Translate('Connection failed') . ' (HTTP ' . $statusCode . ')';
    }

    /**
     * Gemessen wird der GANZE Ruf, samt Token-Erneuerung und Weiterleitungen.
     *
     * Er laeuft in der Gateway-Spur und darf bis zu fuenfzehn Sekunden dauern —
     * so lange bedient das Gateway keinen Hook. Bis zum 14.09.2026 stand diese
     * Last in keiner Messung: das Belegungslog kannte nur `hook` und `aktion`,
     * und der Listen-Abgleich versteckte sich dazwischen.
     */
    public function CalDAVRequest(string $Method, string $Url, string $User, string $Pass, array $Headers, string $Body = '', int $Timeout = 15): array
    {
        $start = microtime(true);
        try {
            return $this->CalDAVRequestIntern($Method, $Url, $User, $Pass, $Headers, $Body, $Timeout);
        } finally {
            $this->Belegung('api', 'caldav ' . $Method, $start);
        }
    }

    private function CalDAVRequestIntern(string $Method, string $Url, string $User, string $Pass, array $Headers, string $Body = '', int $Timeout = 15): array
    {
        // A2: honor an active back-off window without hitting the server.
        if ($this->OAuthIsThrottled('CalDAVRetryAfter')) {
            $this->SendDebug('CalDAV', 'Skipped – backing off until ' . date('H:i:s', $this->ReadAttributeInteger('CalDAVRetryAfter')), 0);
            return ['status' => 429, 'body' => '', 'headers' => [], 'url' => $Url];
        }

        $maxRedirects = 5;
        $currentUrl = $Url;

        for ($i = 0; $i <= $maxRedirects; $i++) {
            $reqHeaders = array_merge([
                'Authorization: Basic ' . base64_encode($User . ':' . $Pass),
                'User-Agent: IP-Symcon ToDoList'
            ], $Headers);

            $opts = [
                'http' => [
                    'method' => $Method,
                    'header' => $reqHeaders,
                    'content' => $Body,
                    'ignore_errors' => true,
                    // R15: PHP's wrapper must not auto-follow — otherwise a redirected
                    // PUT/DELETE executes twice (auto-follow + this manual loop) and the
                    // parsed status belongs to the first response of the chain.
                    'follow_location' => 0,
                    'timeout' => $Timeout
                ]
            ];

            $context = stream_context_create($opts);
            $body = @file_get_contents($currentUrl, false, $context);
            $respHeaders = $http_response_header ?? [];
            $statusCode = $this->GetHttpStatusCode($respHeaders);

            if (in_array($statusCode, [301, 302, 307, 308], true)) {
                $location = $this->GetHttpHeaderValue($respHeaders, 'Location');
                if ($location === '') {
                    break;
                }
                $nextUrl = $this->ResolveUrl($currentUrl, $location);
                // R15: never follow to a different host — the Basic credentials would leak.
                if ((parse_url($nextUrl, PHP_URL_HOST) ?: '') !== (parse_url($currentUrl, PHP_URL_HOST) ?: '')) {
                    $this->SendDebug('CalDAV', 'Refusing cross-host redirect to ' . $nextUrl, 0);
                    break;
                }
                $currentUrl = $nextUrl;
                continue;
            }

            if (in_array($statusCode, [429, 503, 504], true)) {
                $this->OAuthNoteThrottle('CalDAVRetryAfter', $respHeaders, 'CalDAV');
            }

            return [
                'status' => $statusCode,
                'body' => ($body === false) ? '' : $body,
                'headers' => $respHeaders,
                'url' => $currentUrl
            ];
        }

        return [
            'status' => 0,
            'body' => '',
            'headers' => [],
            'url' => $currentUrl
        ];
    }

    public function CalDAVDiscoverCalendars(): array
    {
        $creds = $this->CalDAVGetCredentials();
        if ($creds['url'] === '' || $creds['user'] === '' || $creds['pass'] === '') {
            return [];
        }

        $principal = $this->CalDAVGetPrincipal($creds['url'], $creds['user'], $creds['pass']);
        if ($principal === null) {
            return [];
        }

        $calendarHome = $this->CalDAVGetCalendarHome($creds['url'], $principal, $creds['user'], $creds['pass']);
        if ($calendarHome === null) {
            return [];
        }

        return $this->CalDAVListCalendars($creds['url'], $calendarHome, $creds['user'], $creds['pass']);
    }

    private function CalDAVGetPrincipal(string $BaseUrl, string $User, string $Pass): ?string
    {
        $testUrl = rtrim($BaseUrl, '/') . '/';
        $res = $this->CalDAVRequest(
            'PROPFIND',
            $testUrl,
            $User,
            $Pass,
            [
                'Depth: 0',
                'Content-Type: application/xml; charset=utf-8'
            ],
            '<?xml version="1.0" encoding="utf-8"?><d:propfind xmlns:d="DAV:"><d:prop><d:current-user-principal/></d:prop></d:propfind>',
            15
        );

        if (($res['status'] ?? 0) !== 207 && ($res['status'] ?? 0) !== 200) {
            return null;
        }

        $xml = @simplexml_load_string((string)($res['body'] ?? ''));
        if ($xml === false) {
            return null;
        }

        $xml->registerXPathNamespace('d', 'DAV:');
        $principals = $xml->xpath('//d:current-user-principal/d:href');

        if (!empty($principals)) {
            return (string)$principals[0];
        }

        return null;
    }

    private function CalDAVGetCalendarHome(string $BaseUrl, string $Principal, string $User, string $Pass): ?string
    {
        $principalUrl = $this->ResolveUrl($BaseUrl, $Principal);

        $res = $this->CalDAVRequest(
            'PROPFIND',
            $principalUrl,
            $User,
            $Pass,
            [
                'Depth: 0',
                'Content-Type: application/xml; charset=utf-8'
            ],
            '<?xml version="1.0" encoding="utf-8"?><d:propfind xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav"><d:prop><c:calendar-home-set/></d:prop></d:propfind>',
            15
        );

        if (($res['status'] ?? 0) !== 207) {
            return null;
        }

        $xml = @simplexml_load_string((string)($res['body'] ?? ''));
        if ($xml === false) {
            return null;
        }

        $xml->registerXPathNamespace('d', 'DAV:');
        $xml->registerXPathNamespace('c', 'urn:ietf:params:xml:ns:caldav');

        $homes = $xml->xpath('//c:calendar-home-set/d:href');

        if (!empty($homes)) {
            return (string)$homes[0];
        }

        return null;
    }

    private function CalDAVListCalendars(string $BaseUrl, string $CalendarHome, string $User, string $Pass): array
    {
        $homeUrl = $this->ResolveUrl($BaseUrl, $CalendarHome);

        $res = $this->CalDAVRequest(
            'PROPFIND',
            $homeUrl,
            $User,
            $Pass,
            [
                'Depth: 1',
                'Content-Type: application/xml; charset=utf-8'
            ],
            '<?xml version="1.0" encoding="utf-8"?>' .
                '<d:propfind xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav" xmlns:cs="http://calendarserver.org/ns/">' .
                '<d:prop><d:displayname/><d:resourcetype/><c:supported-calendar-component-set/></d:prop>' .
                '</d:propfind>',
            15
        );

        if (($res['status'] ?? 0) !== 207) {
            return [];
        }

        $xml = @simplexml_load_string((string)($res['body'] ?? ''));
        if ($xml === false) {
            return [];
        }

        $xml->registerXPathNamespace('d', 'DAV:');
        $xml->registerXPathNamespace('c', 'urn:ietf:params:xml:ns:caldav');

        $calendars = [];
        $responses = $xml->xpath('//d:response');

        foreach ($responses as $response) {
            $response->registerXPathNamespace('d', 'DAV:');
            $response->registerXPathNamespace('c', 'urn:ietf:params:xml:ns:caldav');

            $hrefNodes = $response->xpath('d:href');
            $href = !empty($hrefNodes) ? (string)$hrefNodes[0] : '';

            $displayNameNodes = $response->xpath('d:propstat/d:prop/d:displayname');
            $displayName = !empty($displayNameNodes) ? (string)$displayNameNodes[0] : '';

            $resourceTypes = $response->xpath('d:propstat/d:prop/d:resourcetype/c:calendar');
            if (empty($resourceTypes)) {
                continue;
            }

            $supportsTodo = false;
            $components = $response->xpath('d:propstat/d:prop/c:supported-calendar-component-set/c:comp');
            foreach ($components as $comp) {
                $name = (string)($comp->attributes()['name'] ?? '');
                if (strtoupper($name) === 'VTODO') {
                    $supportsTodo = true;
                    break;
                }
            }

            $path = $href;
            if (strpos($href, '://') !== false) {
                $parsed = parse_url($href);
                $path = $parsed['path'] ?? $href;
            }

            $baseParsed = parse_url($BaseUrl);
            $basePath = rtrim($baseParsed['path'] ?? '', '/');
            if ($basePath !== '' && strpos($path, $basePath) === 0) {
                $path = substr($path, strlen($basePath));
            }
            $path = ltrim($path, '/');

            $calendars[] = [
                'name' => $displayName ?: basename($path),
                'path' => $path,
                'href' => $href,
                'supportsTodo' => $supportsTodo
            ];
        }

        usort($calendars, fn($a, $b) => ($b['supportsTodo'] <=> $a['supportsTodo']) ?: strcasecmp($a['name'], $b['name']));

        return $calendars;
    }

    // ──────────────────────────────────────────────────────────────────────────
    // OAuth Webhook Handler
    // ──────────────────────────────────────────────────────────────────────────

    /** OAuth-Rueckleitung von Google bzw. Microsoft. Weiche siehe ProcessHookData(). */
    private function ProcessOAuthHookData(bool $isGoogle): void
    {
        $code = $_GET['code'] ?? '';
        $error = (string)($_GET['error'] ?? '');
        $state = (string)($_GET['state'] ?? '');

        if ($error !== '') {
            // Die Beschreibung MUSS mit: „invalid_request" allein sagt nichts, der
            // Grund steht im AADSTS-Code darin (50011 = Umleitungs-URI passt nicht,
            // 7000218 = oeffentliche Clientflows nicht erlaubt, 50020 = privates
            // Konto in einem Mandanten gesucht). Ohne sie sucht man blind — genau
            // das ist am 22.08.2026 passiert.
            $beschreibung = trim((string)($_GET['error_description'] ?? ''));
            $spur = trim((string)($_GET['error_uri'] ?? ''));
            $this->SendDebug('OAuth', 'Rueckleitung mit Fehler: ' . $error . ' — ' . $beschreibung, 0);
            echo '<html><body style="font-family:sans-serif;padding:1.5rem;line-height:1.5">'
                . '<h1>' . $this->Translate('Authorization failed') . '</h1>'
                . '<p><b>' . htmlspecialchars($error) . '</b></p>'
                . ($beschreibung !== '' ? '<p>' . htmlspecialchars($beschreibung) . '</p>' : '')
                // NUR http/https verlinken. htmlspecialchars maskiert Anfuehrungs-
                // zeichen, aber kein Schema: ein `error_uri=javascript:…` waere ein
                // anklickbarer Link, der im Ursprung dieser Connect-Adresse laeuft —
                // demselben, in dem die Web-App ihr Kopplungs-Token ablegt. Alles
                // andere erscheint als reiner Text.
                . ($spur !== ''
                    ? (preg_match('#^https?://#i', $spur) === 1
                        ? '<p><a href="' . htmlspecialchars($spur) . '" rel="noreferrer noopener">' . htmlspecialchars($spur) . '</a></p>'
                        : '<p>' . htmlspecialchars($spur) . '</p>')
                    : '')
                . '</body></html>';
            return;
        }

        if ($code === '') {
            echo '<html><body><h1>' . $this->Translate('Authorization failed') . '</h1><p>' . $this->Translate('Please try again.') . '</p></body></html>';
            return;
        }

        // R5: one-time state validation (RFC 6749 §10.12). Without it a forged callback could
        // bind an attacker's account to this gateway (login CSRF) and all local items would
        // silently sync into the attacker's list.
        $stateAttr = $isGoogle ? 'GoogleOAuthState' : 'MicrosoftOAuthState';
        $stored = json_decode((string)$this->ReadAttributeString($stateAttr), true);
        $storedState = is_array($stored) ? (string)($stored['state'] ?? '') : '';
        $storedExpires = is_array($stored) ? (int)($stored['expires'] ?? 0) : 0;
        $this->WriteAttributeString($stateAttr, ''); // consume — a state is valid exactly once
        if ($storedState === '' || $state === '' || !hash_equals($storedState, $state) || time() > $storedExpires) {
            $this->SendDebug('OAuth', 'Callback rejected: state missing/mismatched/expired', 0);
            echo '<html><body><h1>' . $this->Translate('Authorization failed') . '</h1><p>' . $this->Translate('Invalid or expired authorization state. Please start the authorization again from the gateway form.') . '</p></body></html>';
            return;
        }

        $success = $isGoogle ? $this->GoogleHandleCallback($code) : $this->MicrosoftHandleCallback($code);
        if ($success) {
            echo '<html><body><h1>' . $this->Translate('Authorization successful') . '</h1><p>' . $this->Translate('You can close this window now.') . '</p><script>setTimeout(function(){window.close();},3000);</script></body></html>';
        } else {
            echo '<html><body><h1>' . $this->Translate('Authorization failed') . '</h1><p>' . $this->Translate('Please try again.') . '</p></body></html>';
        }
    }

    // ──────────────────────────────────────────────────────────────────────────
    // HTTP Helpers
    // ──────────────────────────────────────────────────────────────────────────

    private function GetHttpHeaderValue(array $Headers, string $Name): string
    {
        $needle = strtolower($Name) . ':';
        foreach ($Headers as $h) {
            $lh = strtolower($h);
            if (strpos($lh, $needle) === 0) {
                return trim(substr($h, strlen($needle)));
            }
        }
        return '';
    }

    private function GetHttpStatusCode(array $Headers): int
    {
        foreach ($Headers as $h) {
            if (preg_match('/^HTTP\/\d+\.?\d*\s+(\d+)/', $h, $m)) {
                return (int)$m[1];
            }
        }
        return 0;
    }

    private function ResolveUrl(string $BaseUrl, string $Path): string
    {
        if (strpos($Path, '://') !== false) {
            return $Path;
        }

        $parsed = parse_url($BaseUrl);
        $scheme = $parsed['scheme'] ?? 'https';
        $host = $parsed['host'] ?? '';
        $port = isset($parsed['port']) ? ':' . $parsed['port'] : '';
        $basePath = $parsed['path'] ?? '/';

        if ($Path === '') {
            $Path = $basePath;
        } elseif ($Path[0] !== '/') {
            $dir = $basePath;
            if ($dir === '') {
                $dir = '/';
            }
            if (substr($dir, -1) !== '/') {
                $dir .= '/';
            }
            $Path = $dir . ltrim($Path, '/');
        }

        if ($Path !== '' && $Path[0] !== '/') {
            $Path = '/' . $Path;
        }

        return $scheme . '://' . $host . $port . $Path;
    }

    // ──────────────────────────────────────────────────────────────────────────
    // Status Helpers
    // ──────────────────────────────────────────────────────────────────────────

    private function GetGoogleStatusLabel(): string
    {
        $connected = $this->GoogleIsConnected();
        return $this->Translate('Status') . ': ' . ($connected ? $this->Translate('Connected') : $this->Translate('Not connected'));
    }

    private function GetMicrosoftStatusLabel(): string
    {
        $connected = $this->MicrosoftIsConnected();
        return $this->Translate('Status') . ': ' . ($connected ? $this->Translate('Connected') : $this->Translate('Not connected'));
    }

    // ──────────────────────────────────────────────────────────────────────────
    // Form Builders
    // ──────────────────────────────────────────────────────────────────────────

    private function GetGoogleFormElements(): array
    {
        return [
            'type' => 'ExpansionPanel',
            'caption' => $this->Translate('Google Tasks'),
            'items' => [
                [
                    'type' => 'ValidationTextBox',
                    'caption' => $this->Translate('Redirect URI'),
                    'value' => $this->OAuthGetRedirectUri('/hook/todogateway_google/'),
                    'width' => '550px',
                    'enabled' => true
                ],
                [
                    'type' => 'ValidationTextBox',
                    'name' => 'GoogleClientID',
                    'caption' => $this->Translate('Client ID'),
                    'width' => '400px'
                ],
                [
                    'type' => 'PasswordTextBox',
                    'name' => 'GoogleClientSecret',
                    'caption' => $this->Translate('Client Secret'),
                    'width' => '400px'
                ],
                [
                    'type' => 'RowLayout',
                    'items' => [
                        [
                            'type' => 'Button',
                            'caption' => $this->Translate('Authorize with Google'),
                            'onClick' => 'echo TGW_GoogleGetAuthUrl($id);'
                        ],
                        [
                            'type' => 'Button',
                            'caption' => $this->Translate('Test Connection'),
                            'onClick' => 'echo TGW_GoogleTestConnection($id);'
                        ],
                        [
                            'type' => 'Button',
                            'caption' => $this->Translate('Disconnect'),
                            'onClick' => 'echo TGW_GoogleDisconnect($id);'
                        ]
                    ]
                ],
                [
                    'type' => 'Label',
                    'caption' => $this->GetGoogleStatusLabel()
                ]
            ]
        ];
    }

    private function GetMicrosoftFormElements(): array
    {
        // Ueber IPS_GetConfiguration und nicht ReadPropertyString: die Eigenschaft ist
        // neu und existiert vor dem naechsten Kernel-Neustart nicht — das Lesen
        // gaebe eine PHP-Warnung, die kein try/catch faengt.
        $cfg = json_decode((string)@IPS_GetConfiguration($this->InstanceID), true);
        $msMode = (is_array($cfg) && ($cfg['MicrosoftAuthMode'] ?? '') === 'device') ? 'device' : 'code';
        return [
            'type' => 'ExpansionPanel',
            'caption' => $this->Translate('Microsoft To Do'),
            'items' => [
                [
                    'type' => 'Select',
                    'name' => 'MicrosoftAuthMode',
                    'caption' => $this->Translate('Sign-in method'),
                    'width' => '400px',
                    // Ohne onChange wirkte die Auswahl erst NACH dem Speichern: die
                    // Sichtbarkeiten unten stammen aus der gespeicherten
                    // Konfiguration. Wer auf „Gerätecode" stellte, sah die beiden
                    // zugehoerigen Knoepfe nicht — sie schienen zu fehlen.
                    // Bewusst ueber IPS_RequestAction und nicht ueber eine neue
                    // public TGW_-Methode: die gaebe es erst nach einem
                    // Kernel-Neustart (Muster wie bei AppRequestAction).
                    'onChange' => 'IPS_RequestAction($id, "MicrosoftAuthMode", $MicrosoftAuthMode);',
                    'options' => [
                        ['caption' => $this->Translate('Redirect (needs Client Secret and Redirect URI)'), 'value' => 'code'],
                        ['caption' => $this->Translate('Device code (no secret, enter a code in the browser)'), 'value' => 'device'],
                    ]
                ],
                [
                    'type' => 'Label',
                    'caption' => $this->Translate('The device code needs neither a secret nor a redirect URI — no redirect occurs in that flow. In the app registration, "Allow public client flows" must be set to Yes, otherwise Microsoft answers with AADSTS7000218 and asks for a secret. Private Microsoft accounts work with both methods; with the device code you sign in a second time on the verification page, because the box cannot reach your cookies.')
                ],
                [
                    'type' => 'ValidationTextBox',
                    // Name nur, damit onChange die Sichtbarkeit umschalten kann —
                    // es gibt keine Property dieses Namens (der Wert ist berechnet).
                    'name' => 'MsRedirectUriInfo',
                    'caption' => $this->Translate('Redirect URI'),
                    'value' => $this->OAuthGetRedirectUri('/hook/todogateway_microsoft/'),
                    'width' => '750px',
                    'enabled' => true,
                    'visible' => $msMode === 'code'
                ],
                [
                    'type' => 'ValidationTextBox',
                    'name' => 'MicrosoftClientID',
                    'caption' => $this->Translate('Client ID'),
                    'width' => '400px'
                ],
                [
                    'type' => 'PasswordTextBox',
                    'name' => 'MicrosoftClientSecret',
                    'caption' => $this->Translate('Client Secret'),
                    'width' => '400px',
                    'visible' => $msMode === 'code'
                ],
                [
                    /* Nur noch lesbar, der erklaerende Hinweis ist weg (29.08.2026,
                       Nutzerentscheid): "common" ist fuer diese App-Registrierung
                       der einzige sinnvolle Wert, ein Tippfehler hier sperrte
                       private Konten mit AADSTS50020 aus. Die Vorgabe kommt aus
                       Create(); wer wirklich einen Mandanten braucht, setzt ihn
                       per IPS_SetProperty. */
                    'type' => 'ValidationTextBox',
                    'name' => 'MicrosoftTenant',
                    'caption' => $this->Translate('Tenant'),
                    'width' => '400px',
                    'enabled' => false
                ],
                [
                    'type' => 'RowLayout',
                    'items' => [
                        [
                            'type' => 'Button',
                            'name' => 'MsAuthorizeButton',
                            'caption' => $this->Translate('Authorize with Microsoft'),
                            'onClick' => 'echo TGW_MicrosoftGetAuthUrl($id);',
                            'visible' => $msMode === 'code'
                        ],
                        [
                            'type' => 'Button',
                            'name' => 'MsDeviceStartButton',
                            'caption' => $this->Translate('Request device code'),
                            'onClick' => 'echo TGW_MicrosoftDeviceStart($id);',
                            'visible' => $msMode === 'device'
                        ],
                        [
                            'type' => 'Button',
                            'name' => 'MsDeviceFinishButton',
                            'caption' => $this->Translate('Complete sign-in'),
                            'onClick' => 'echo TGW_MicrosoftDeviceFinish($id);',
                            'visible' => $msMode === 'device'
                        ],
                        [
                            'type' => 'Button',
                            'caption' => $this->Translate('Test Connection'),
                            'onClick' => 'echo TGW_MicrosoftTestConnection($id);'
                        ],
                        [
                            'type' => 'Button',
                            'caption' => $this->Translate('Disconnect'),
                            'onClick' => 'echo TGW_MicrosoftDisconnect($id);'
                        ]
                    ]
                ],
                [
                    'type' => 'Label',
                    'caption' => $this->GetMicrosoftStatusLabel()
                ]
            ]
        ];
    }

    /**
     * Panel „KI E-Mail Analyse".
     *
     * Aufbau: Einleitung, darunter die beiden Wege als je ein aufklappbares
     * Panel — zuerst die Postfaecher, dann Mailgun — und unten, was fuer beide
     * gilt. Bewusst in PHP gebaut und nicht in form.json: beide Tabellen fuehren
     * je Familienmitglied eine Zeile, und die stehen erst zur Laufzeit fest.
     */
    private function GetMailFormElements(): array
    {
        return [
            'type'     => 'ExpansionPanel',
            'caption'  => $this->Translate('AI e-mail analysis'),
            'expanded' => false,
            'items'    => [
                [
                    'type'    => 'Label',
                    'caption' => $this->Translate("Many people know the problem: every day e-mails pour in from school, sports clubs, after-school care, day care or parent groups. Every one of them with some to-do, some information, some date. It is easy to lose track.\n\nThe AI e-mail analysis takes that work off your hands: no more typing out appointments and tasks. The AI reads the mail, recognises appointments and tasks and shows them as suggestions. Take them over into the calendar or the task list with one click.\n\nThe analysis runs only with the consent given under \"AI features\" — the privacy notice there also covers the e-mail paths.")                ],
                [
                    // Wegweiser vor die beiden Panels: eingeklappt verraten deren
                    // Beschriftungen nicht, worin sich die Wege unterscheiden.
                    'type'    => 'Label',
                    'caption' => $this->Translate("There are two ways to get mail in — use one of them or both:\n\n1. Mailbox via IMAP: Symcon polls a mailbox. A sender filter is possible but not required, and each family member can be given their own mailbox.\n\n2. Forward mail to Symcon: you forward the mail that matters to Symcon. There is one general family address, and every family member gets an own receiving address. This needs a free account with the Mailgun service. The upside: you keep full control over which mail reaches Symcon.")
                ],
                $this->GetMailBoxPanel(),
                $this->GetMailHookPanel(),
                [
                    'type'    => 'Label',
                    'bold'    => true,
                    'caption' => $this->Translate('Applies to both ways')
                ],
                [
                    'type'    => 'CheckBox',
                    'name'    => 'MailReadAttachments',
                    'caption' => $this->Translate('Also read PDF and image attachments')
                ],
                [
                    'type'  => 'RowLayout',
                    'items' => [
                        [
                            'type'    => 'Button',
                            'caption' => $this->Translate('Fetch and analyze now'),
                            'onClick' => 'IPS_RequestAction($id, \'MailScanNow\', 0);'
                        ],
                        [
                            'type'    => 'Button',
                            'caption' => $this->Translate('Forget processed mail'),
                            'onClick' => 'IPS_RequestAction($id, \'MailForget\', 0);'
                        ]
                    ]
                ],
                [
                    'type'    => 'Label',
                    'caption' => $this->Translate('Analysed mail stays in the mailbox but is not looked at again. "Forget processed mail" clears that memory — use it after fixing an address or sender list, then everything still in the mailbox is analysed once more.')
                ]
            ]
        ];
    }

    /**
     * Erstes Panel: die Postfaecher.
     *
     * Eingeklappt als Vorgabe, damit der Bereich nicht mit zwei vollen
     * Einstellungssaetzen aufschlaegt.
     *
     * Zugeordnet wird hier ueber das POSTFACH, nicht ueber die Empfaengeradresse:
     * Wer ein eigenes Postfach hat, ist damit erkannt, und im Haushalts-Postfach
     * ist ohnehin niemand bestimmter gemeint. Eine Adressliste braucht dieser Weg
     * deshalb nicht mehr — sie steht beim Webhook, wo sie gebraucht wird.
     */
    private function GetMailBoxPanel(): array
    {
        // Ein Formularfeld auf eine Eigenschaft zu setzen, die es noch nicht gibt,
        // laesst „Uebernehmen" scheitern: Eigenschaften entstehen in Create() und
        // damit erst beim naechsten Kernel-Start. Bis dahin lieber ein Hinweis
        // als ein Feld, das die Eingabe schluckt.
        $cfg = json_decode((string)@IPS_GetConfiguration($this->InstanceID), true);
        $allgemein = is_array($cfg) && array_key_exists('MailBoxGeneral', $cfg)
            ? [
                'type'         => 'SelectInstance',
                'name'         => 'MailBoxGeneral',
                'width'        => '800px',
                'validModules' => [self::IMAP_MODULE_GUID],
                'caption'      => $this->Translate('Household mailbox (no member assignment)')
            ]
            : [
                'type'    => 'Label',
                'caption' => $this->Translate('The field for the household mailbox appears after the next Symcon restart — it is a new setting, and those only exist once the kernel has loaded the module again.')
            ];

        return [
            'type'     => 'ExpansionPanel',
            'caption'  => $this->Translate('1. Fetch mail from IMAP mailboxes'),
            'expanded' => false,
            'items'    => [
                [
                    'type'    => 'CheckBox',
                    'name'    => 'MailEnabled',
                    'caption' => $this->Translate('Analyze incoming mail')
                ],
                $allgemein,
                [
                    'type'      => 'ValidationTextBox',
                    'name'      => 'MailSenderAllow',
                    'caption'   => $this->Translate('Allowed senders for the household mailbox (one per line, "@domain.tld" for a whole domain; empty = all)'),
                    'multiline' => true,
                    'width'     => '800px'
                ],
                [
                    'type'    => 'Label',
                    'caption' => $this->Translate('Careful with forwarded mail: it carries YOUR address as the sender, not the original one — so there your own address is the one that belongs in the list.')
                ],
                $this->GetMailBoxList()
            ]
        ];
    }

    /**
     * Die Zuordnungstabelle: je Familienmitglied eine Zeile.
     *
     * Die Zeilen entstehen aus der Mitgliederliste, nicht aus dem Gespeicherten —
     * deshalb `loadValuesFromConfiguration => false`. Die Konsole wuerde das
     * Gespeicherte sonst nach ZEILENNUMMER ueber die Vorgaben mischen; nach dem
     * Umbenennen oder Loeschen eines Mitglieds saesse die Einstellung dann beim
     * falschen. Zugeordnet wird hier ueber die Mitglieds-ID, die als unsichtbare
     * Spalte mitreist.
     */
    private function GetMailBoxList(): array
    {
        $gespeichert = [];
        foreach ((array)json_decode((string)$this->MailProp('MailBoxes', '[]'), true) as $zeile) {
            if (is_array($zeile)) {
                $gespeichert[trim((string)($zeile['UserID'] ?? ''))] = $zeile;
            }
        }

        $zeilen = [];
        foreach ($this->LoadUsers() as $u) {
            $id  = (string)($u['id'] ?? '');
            $alt = $gespeichert[$id] ?? [];
            $zeilen[] = [
                'UserID'      => $id,
                'Name'        => (string)($u['name'] ?? ''),
                'InstanceID'  => (int)($alt['InstanceID'] ?? 0),
                'SenderAllow' => (string)($alt['SenderAllow'] ?? '')
            ];
        }

        return [
            'type'     => 'List',
            'name'     => 'MailBoxes',
            'caption'  => $this->Translate('Member mailboxes: appointments and tasks are assigned to the matching family member automatically'),
            'rowCount' => max(2, count($zeilen)),
            'add'      => false,
            'delete'   => false,
            'loadValuesFromConfiguration' => false,
            'values'   => $zeilen,
            'columns'  => [
                [
                    'caption' => $this->Translate('Member'),
                    'name'    => 'Name',
                    'width'   => '160px',
                    'add'     => ''
                ],
                [
                    'caption' => $this->Translate('IMAP instance'),
                    'name'    => 'InstanceID',
                    'width'   => '280px',
                    'add'     => 0,
                    'edit'    => ['type' => 'SelectInstance', 'moduleID' => self::IMAP_MODULE_GUID]
                ],
                [
                    'caption' => $this->Translate('Allowed senders (empty = every mail is analysed)'),
                    'name'    => 'SenderAllow',
                    'width'   => 'auto',
                    'add'     => '',
                    'edit'    => ['type' => 'ValidationTextBox']
                ],
                [
                    // Traegt die Zuordnung, gehoert aber nicht ins Bild.
                    'caption' => 'UserID',
                    'name'    => 'UserID',
                    'width'   => '10px',
                    'visible' => false,
                    'add'     => '',
                    'edit'    => ['type' => 'ValidationTextBox', 'visible' => false]
                ]
            ]
        ];
    }

    /**
     * WebUntis. Eigenes Panel neben den Klassenseiten: dieselbe Schule, aber
     * eine ganz andere Quelle — und beim Suchen eines Fehlers soll klar sein,
     * welche gemeint ist.
     */
    private function GetUntisPanel(): array
    {
        // Die Mitgliederwahl der Liste steckt jetzt in UntisStudentsSpalten() —
        // dieselbe Quelle, aus der der Knopf „Schueler abrufen" sie neu setzt.
        $stand = json_decode((string)$this->MailAttr('UntisStatus', '{}'), true);
        $zeile = is_array($stand) && ($stand['text'] ?? '') !== ''
            ? sprintf($this->Translate('Last run %1$s: %2$s'),
                date('d.m.Y H:i', (int)($stand['t'] ?? 0)), (string)$stand['text'])
            : $this->Translate('Not run yet.');

        return [
            'type'     => 'ExpansionPanel',
            'caption'  => $this->Translate('WebUntis (timetable, substitutions and homework)'),
            'expanded' => false,
            'items'    => [
                ['type' => 'Label', 'caption' => $this->Translate('Fetches the timetable including substitutions and cancellations and writes it into a SymDo Timetable instance. Server and school name come from the Untis school search — the address in the browser shows both: https://SERVER/WebUntis/?school=SCHOOL')],
                ['type' => 'CheckBox', 'name' => 'UntisEnabled', 'caption' => $this->Translate('Fetch from WebUntis')],
                ['type' => 'RowLayout', 'items' => [
                    ['type' => 'ValidationTextBox', 'name' => 'UntisServer', 'width' => '280px',
                     'caption' => $this->Translate('Server (e.g. xyz.webuntis.com)')],
                    ['type' => 'ValidationTextBox', 'name' => 'UntisSchool', 'width' => '220px',
                     'caption' => $this->Translate('School name in the address')],
                ]],
                ['type' => 'RowLayout', 'items' => [
                    ['type' => 'ValidationTextBox', 'name' => 'UntisUser', 'width' => '220px',
                     'caption' => $this->Translate('User')],
                    ['type' => 'PasswordTextBox', 'name' => 'UntisPassword', 'width' => '220px',
                     'caption' => $this->Translate('Password')],
                    ['type' => 'NumberSpinner', 'name' => 'UntisIntervalMinutes', 'minimum' => 15,
                     'maximum' => 1440, 'suffix' => ' min',
                     'caption' => $this->Translate('Fetch every')],
                ]],
                /* Was „automatisch" heisst, gehoert VOR den Knopf: die meisten
                   muessen gar nichts abrufen und nichts waehlen. */
                ['type' => 'Label', 'caption' => $this->Translate('One row per child. „WebUntis name" answers „whose timetable?": press „Fetch students" once, then pick the name. Only the children of the entered account appear there — with a student login the account itself. An empty row still works: the fetch then resolves it on its own, the account or the child whose name matches the family member.')],
                /* Der Knopf steht UEBER der Liste: er fuellt die Auswahl in
                   ihrer Spalte „WebUntis Name", und man liest von oben nach
                   unten. Er holt ausschliesslich die Kinder DIESES Kontos
                   (app/data) — nicht die Schuelerliste der Schule. */
                ['type' => 'Button', 'caption' => $this->Translate('Fetch students'),
                 'onClick' => 'IPS_RequestAction($id, \'UntisFetchStudents\', 0);'],
                ['type' => 'List', 'name' => 'UntisStudents', 'rowCount' => 3,
                 'add' => true, 'delete' => true,
                 'caption' => $this->Translate('Students'),
                 // Spalten aus EINER Quelle: der Knopf oben setzt dieselben neu.
                 'columns' => $this->UntisStudentsSpalten()],
                // Erst wer, dann was: die Kurswahl steht unter der Kinderliste.
                ...$this->UntisKurswahlFelder(),
                /* Die Meldung haengt an keinem der Mail-Schalter: sie kommt aus
                   Untis und soll auch dann gehen koennen, wenn die Mailanalyse
                   schweigt. */
                ['type' => 'CheckBox', 'name' => 'UntisPush',
                 'caption' => $this->Translate('Push on cancellations and substitutions')],
                ['type' => 'Label', 'caption' => $this->Translate('Goes to the devices of the assigned family member, once per lesson — not again on every fetch.')],
                /* Pruefungen (24.09.2026): eigener Schalter, eigene Zeile. Die
                   Vorabend-Meldung laeuft zur Uhrzeit der Hausaufgaben-
                   Erinnerung (Bereich Benachrichtigungen). */
                ['type' => 'CheckBox', 'name' => 'UntisExamPush',
                 'caption' => $this->Translate('Push on exams: new in the plan, moved, cancelled — and the evening before')],
                ['type' => 'CheckBox', 'name' => 'UntisNotePush',
                 'caption' => $this->Translate('Push on a new lesson note from the teacher (e.g. "vocabulary test")')],
                ['type' => 'NumberSpinner', 'name' => 'UntisExamStudyDays', 'minimum' => 0,
                 'maximum' => 30, 'suffix' => ' ' . $this->Translate('days'),
                 'caption' => $this->Translate('Study reminder as homework, days before the exam (0 = off)')],
                ['type' => 'Label', 'caption' => $this->Translate('Exams are read eight weeks ahead and shown above the homework, marked in the timetable and mentioned in the briefing. The study reminder is an ordinary homework entry of the child, due the day before — it follows the exam when it is moved and disappears when it is cancelled, as long as it is still open. Nothing is reported on the first fetch.')],
                /* Aus als Vorgabe: es ist ein Zugriff mehr je Durchlauf, und
                   wer seine Hausaufgaben von Hand pflegt, soll das nach einem
                   Modul-Update nicht anders vorfinden. */
                ['type' => 'CheckBox', 'name' => 'UntisHomework',
                 'caption' => $this->Translate('Also fetch homework')],
                ['type' => 'Label', 'caption' => $this->Translate('Takes over what the school has entered — subject, due date, text and tick. Entries added by hand stay untouched, and a tick set at home is never removed by the fetch. The tick stays in SymDo: the account may only READ homework in WebUntis.')],
                ['type' => 'Label', 'name' => 'UntisStatusLabel', 'caption' => $zeile],
                ['type' => 'RowLayout', 'items' => [
                    ['type' => 'Button', 'caption' => $this->Translate('Test connection'),
                     'onClick' => 'IPS_RequestAction($id, \'UntisTest\', 0);'],
                    ['type' => 'Button', 'caption' => $this->Translate('Dry run'),
                     'onClick' => 'IPS_RequestAction($id, \'UntisScanNow\', 0);'],
                    ['type' => 'Button', 'caption' => $this->Translate('Fetch and apply now'),
                     'onClick' => 'IPS_RequestAction($id, \'UntisScanApply\', 0);'],
                ]],
            ],
        ];
    }

    /**
     * Klassenseiten (Edumaps).
     *
     * Eigenes Panel unter der Mailanalyse: es ist derselbe Weg in dieselben
     * Vorschlaege, nur eine andere Quelle — und beim Suchen eines Fehlers soll
     * klar sein, welche gemeint ist.
     */
    private function GetEduPanel(): array
    {
        $mitglieder = [['caption' => $this->Translate('— none —'), 'value' => '']];
        try {
            foreach ($this->LoadUsers() as $u) {
                $name = trim((string)($u['name'] ?? ''));
                if ($name !== '') {
                    $mitglieder[] = ['caption' => $name, 'value' => (string)($u['id'] ?? '')];
                }
            }
        } catch (Throwable $e) {
            // ohne Mitgliederliste eben nur „keins"
        }
        $stand = json_decode((string)$this->MailAttr('EduStatus', '{}'), true);
        $zeile = is_array($stand) && ($stand['text'] ?? '') !== ''
            ? sprintf($this->Translate('Last check %1$s: %2$s'),
                date('d.m.Y H:i', (int)($stand['t'] ?? 0)), (string)$stand['text'])
            : $this->Translate('Not checked yet.');

        /* Die in der App geloeschten Seiten. Sie liegen im Notiz-Bestand, nicht
           in einer Eigenschaft — deshalb `values` statt einer Property-Liste. */
        $gesperrt = [];
        $gesperrteAdressen = [];
        foreach ($this->EduGesperrteSeitenPublic() as $b) {
            $gesperrt[] = ['name' => $b['name'] !== '' ? $b['name'] : $this->Translate('Class page'),
                           'url'  => $b['url'] !== '' ? $b['url'] : $b['key'],
                           'key'  => $b['key']];
            $gesperrteAdressen[rtrim($b['url'], '/')] = true;
        }
        /* Eine EINGETRAGENE Seite bleibt in der Liste oben stehen, wird aber
           nicht mehr gespiegelt. Ohne diesen Hinweis waere das ein Raetsel:
           Seite da, Haken gesetzt, und trotzdem passiert nichts. */
        $gesperrtEingetragen = [];
        foreach (json_decode((string)@IPS_GetProperty($this->InstanceID, 'EduPages'), true) ?: [] as $s) {
            $u = rtrim((string)($s['url'] ?? ''), '/');
            if ($u !== '' && isset($gesperrteAdressen[$u])) {
                $gesperrtEingetragen[] = (string)($s['name'] ?? $u);
            }
        }
        $hinweisGesperrt = $gesperrtEingetragen === [] ? '' : sprintf(
            $this->Translate('Blocked despite being listed above: %s — deleted in app or tile. Release it below to mirror it again.'),
            implode(', ', $gesperrtEingetragen));

        /* Der Knopf fuer den Umzug erscheint nur, wenn im Notizen-Bestand
           wirklich noch Klassenseiten-Ordner liegen. Der Umzug lief einmal von
           selbst; ein Knopf, der jedes Mal „nichts zu holen" antwortet, ist
           Ballast und laesst vermuten, es sei noch etwas zu tun. */
        $umzugNoetig = true;
        try {
            $umzugNoetig = $this->EduHatKlassenseiten($this->NotesStore());
        } catch (Throwable $e) {
            // Bestand nicht lesbar: dann lieber anbieten als verstecken.
        }

        return [
            'type'     => 'ExpansionPanel',
            'caption'  => $this->Translate('Class pages (Edumaps)'),
            'expanded' => false,
            'items'    => [
                ['type' => 'Label', 'caption' => $this->Translate('The class page of the school as a source for SymDo: every card with its text, its files and its booking situation. Two things happen with it — the cards are mirrored so that app and tile can show them, and changed cards go to the AI for analysis, to find and suggest appointments, tasks and notes.')],

                // ── 1. Welche Seiten, wie oft ──────────────────────────────
                ['type' => 'ExpansionPanel', 'expanded' => true,
                 'caption' => $this->Translate('1. Pages'),
                 'items' => [
                    ['type' => 'CheckBox', 'name' => 'EduEnabled',
                     'caption' => $this->Translate('Watch class pages')],
                    ['type' => 'List', 'name' => 'EduPages', 'rowCount' => 3,
                     'add' => true, 'delete' => true,
                     'caption' => $this->Translate('Pages'),
                     'columns' => [
                         ['caption' => $this->Translate('Name'), 'name' => 'name', 'width' => '140px',
                          'add' => '', 'edit' => ['type' => 'ValidationTextBox']],
                         // Die Adresse ist der Zugang — sie steht hier und nirgends sonst.
                         ['caption' => $this->Translate('Address'), 'name' => 'url', 'width' => 'auto',
                          'add' => '', 'edit' => ['type' => 'ValidationTextBox']],
                         ['caption' => $this->Translate('For'), 'name' => 'userId', 'width' => '140px',
                          'add' => '', 'edit' => ['type' => 'Select', 'options' => $mitglieder]],
                     ]],
                    ['type' => 'NumberSpinner', 'name' => 'EduIntervalHours', 'minimum' => 1, 'maximum' => 48,
                     'caption' => $this->Translate('Update interval'), 'suffix' => ' h'],
                    ['type' => 'CheckBox', 'name' => 'EduFollowLinks',
                     'caption' => $this->Translate('Also follow pages linked from these')],
                    /* „Map" ist bei Edumaps die SEITE und nicht die Karte darauf.
                       Die deutsche Fassung hat das lange verwechselt — deshalb
                       heisst hier ueberall „Seite" die Seite und „Karte" nur der
                       Kasten darauf. */
                    ['type' => 'Label', 'caption' => $this->Translate('Linked pages are treated like the entered ones: mirrored and analysed. Only the chain stays one level deep — no links are followed from a linked page. Each of them gets its own folder and belongs to the child of the page it was found on.')],
                 ]],

                // ── 2. Der Spiegel: was App und Kachel zeigen ─────────────
                ['type' => 'ExpansionPanel', 'expanded' => false,
                 'caption' => $this->Translate('2. Show in SymDo'),
                 'items' => [
                    /* Zweiter, unabhaengiger Weg neben der KI: 1:1 ablegen statt
                       auswerten. Kostet keinen KI-Aufruf und laeuft deshalb auch
                       beim ersten Lauf. */
                    ['type' => 'CheckBox', 'name' => 'EduToNotes',
                     'caption' => $this->Translate('Mirror cards into SymDo')],
                    ['type' => 'Label', 'caption' => $this->Translate('Each card comes over with its full text and its files: one folder per child, inside it one per page. Cards that vanish from the page move to the „Archive" section — nothing is deleted on its own.')],
                    ['type' => 'Label', 'caption' => $this->Translate('Visible in the „Class pages" area of the app and in the tile of the same name. Without this switch nothing is stored, and both stay empty.')],
                 ]],

                // ── 3. Die KI: Vorschlaege und Meldung ────────────────────
                ['type' => 'ExpansionPanel', 'expanded' => false,
                 'caption' => $this->Translate('3. AI suggestions'),
                 'items' => [
                    ['type' => 'Label', 'caption' => $this->Translate('A changed card goes through the same chain as a school mail: analysis, then a suggestion in the AI inbox that someone checks and accepts — nothing is created unasked. The first check only notes what is there. The suggestions count towards the daily AI limit.')],
                    ['type' => 'CheckBox', 'name' => 'EduPush',
                     'caption' => $this->Translate('Push on changes to the class page')],
                    ['type' => 'Label', 'caption' => $this->Translate('One message per check, not one per card: how many cards were updated and how many suggestions are waiting.')],
                    /* Auswerten, was schon im Merker steht — ein Griff von Hand
                       fuer den Bestand. Jede Karte kostet einen KI-Aufruf,
                       deshalb steht der Knopf HIER und nicht bei den
                       Alltagsknoepfen. */
                    ['type' => 'Button', 'caption' => $this->Translate('Evaluate all cards'),
                     'confirm' => $this->Translate('Every card is sent to the AI, including the ones already noted. That costs one request per card. Continue?'),
                     'onClick' => 'IPS_RequestAction($id, \'EduScanAll\', 0);'],
                 ]],

                // ── 4. Stand, Sperren, Eingriffe ──────────────────────────
                ['type' => 'ExpansionPanel', 'expanded' => true,
                 'caption' => $this->Translate('4. Status and maintenance'),
                 'items' => [
                    ['type' => 'Label', 'name' => 'EduStatusLabel', 'caption' => $zeile],
                    ['type' => 'Button', 'caption' => $this->Translate('Check now'),
                     'onClick' => 'IPS_RequestAction($id, \'EduScanNow\', 0);'],
                    /* Gesperrte Seiten: in App oder Kachel geloescht. Sie stehen
                       NICHT als Eigenschaft da, sondern im Bestand — die Liste
                       wird deshalb mit `values` gefuellt und ist nicht
                       bearbeitbar. */
                    ['type' => 'List', 'name' => 'EduBlockedList', 'rowCount' => 3,
                     'caption' => $this->Translate('Blocked class pages (deleted in app or tile)'),
                     'columns' => [
                         ['caption' => $this->Translate('Name'), 'name' => 'name', 'width' => '200px'],
                         ['caption' => $this->Translate('Address'), 'name' => 'url', 'width' => 'auto'],
                     ],
                     'values' => $gesperrt],
                    ['type' => 'Button', 'caption' => $this->Translate('Release selected page'),
                     'onClick' => 'IPS_RequestAction($id, \'EduUnblock\', json_encode($EduBlockedList));'],
                    ['type' => 'Label', 'caption' => $hinweisGesperrt,
                     'visible' => $hinweisGesperrt !== ''],
                    ['type' => 'RowLayout', 'items' => [
                        ['type' => 'Button', 'caption' => $this->Translate('Forget noted cards'),
                         'onClick' => 'IPS_RequestAction($id, \'EduForget\', 0);'],
                        ['type' => 'Button', 'caption' => $this->Translate('Forget linked pages'),
                         'onClick' => 'IPS_RequestAction($id, \'EduForgetFound\', 0);'],
                        /* Einmaliger Umzug der Karten aus den Notizen — nur
                           solange dort noch welche liegen. */
                        ['type' => 'Button', 'caption' => $this->Translate('Move cards out of the notes'),
                         'visible' => $umzugNoetig,
                         'onClick' => 'IPS_RequestAction($id, \'EduMigrateNow\', 0);'],
                    ]],
                 ]],
            ],
        ];
    }

    /**
     * Zweites Panel: Mail per Webhook (Mailgun).
     *
     * Bewusst ein eigenes Panel und nicht zwischen die Postfach-Felder gemischt
     * — es sind zwei getrennte Wege in dieselbe Analyse, und der Nutzer soll
     * beim Suchen eines Fehlers wissen, welcher davon gemeint ist.
     *
     * Oben der Weg mit API-Schluessel: ein Knopf richtet Route, Token und
     * Signaturschluessel ein (MailHookMailgunRun). Der Handweg bleibt als
     * Rueckfall im Unterpanel „Manual setup" — dort werden Adresse und
     * Anleitung berechnet, weil ein falsch abgetippter Token eine Stunde Suche
     * kostet. Das Domain-Feld steht oben: der Knopf liest es, und seine
     * Rueckfrage bei mehreren Domains verweist genau darauf.
     */
    private function GetMailHookPanel(): array
    {
        $teile   = $this->MailHookSetupParts(trim((string)$this->MailProp('MailHookSecret', '')));
        $wartend = count($this->MailHookQueueFiles());

        return [
            'type'     => 'ExpansionPanel',
            'caption'  => $this->Translate('2. Forward mail to Symcon'),
            'expanded' => false,
            'items'    => [
                [
                    'type'    => 'Label',
                    'caption' => $this->Translate('Set up a free account at https://www.mailgun.com, create an API key there and enter it below. "Set up Mailgun" does the rest: it finds your domain, creates the route to Symcon, fetches the signing key and switches reception on.')
                ],
                [
                    'type'    => 'Label',
                    'caption' => $this->Translate('Tip: create a key of its own for Symcon in Mailgun (API keys, role Developer or Admin — free plans only offer Admin). It is stored in this instance; a key of its own can be revoked at any time without affecting anything else.')
                ],
                [
                    'type'    => 'CheckBox',
                    'name'    => 'MailHookEnabled',
                    'caption' => $this->Translate('Activate mail analysis')
                ],
                [
                    'type'    => 'PasswordTextBox',
                    'name'    => 'MailHookApiKey',
                    'width'   => '400px',
                    'caption' => $this->Translate('Mailgun API key')
                ],
                [
                    'type'    => 'ValidationTextBox',
                    'name'    => 'MailHookBase',
                    'width'   => '400px',
                    'caption' => $this->Translate('Mailgun domain — filled in by the button; enter it only if the account has several (or a fixed address for plus tags)')
                ],
                [
                    'type'    => 'Button',
                    'caption' => $this->Translate('Set up Mailgun'),
                    /* Die Werte des OFFENEN Formulars mitreichen — wie beim
                       Adressknopf: sonst griffe der Knopf auf den gespeicherten
                       Stand zu, und ein gerade eingefuegter Schluessel fehlte. */
                    'onClick' => 'IPS_RequestAction($id, \'MailHookMailgunSetup\', json_encode(['
                        . '"key" => $MailHookApiKey, "domain" => $MailHookBase, "token" => $MailHookSecret, '
                        . '"addresses" => iterator_to_array($MailAddresses)]));'
                ],
                [
                    // Rueckmeldung von Einrichten und neuem Token. Bewusst ein
                    // Label und kein echo: eine Ausgabe aus RequestAction meldet
                    // Symcon als Skriptfehler samt Dateiname und Zeilennummer.
                    'type'    => 'Label',
                    'name'    => 'MailHookStatus',
                    'caption' => ''
                ],
                [
                    'type'     => 'ExpansionPanel',
                    'caption'  => $this->Translate('Manual setup (without API key)'),
                    'expanded' => false,
                    'items'    => [
                        [
                            'type'    => 'Label',
                            'caption' => $this->Translate('Only needed without an API key: enter the domain above, generate a token, create the route in Mailgun by hand as described below, paste the signing key and press Apply. With an API key stored, "Generate new token" moves the route in Mailgun along by itself.')
                        ],
                        [
                            'type'  => 'RowLayout',
                            'items' => [
                                [
                                    'type'    => 'PasswordTextBox',
                                    'name'    => 'MailHookSecret',
                                    'width'   => '380px',
                                    'caption' => $this->Translate('Webhook token')
                                ],
                                [
                                    'type'    => 'Button',
                                    'caption' => $this->Translate('Generate new token'),
                                    'onClick' => 'IPS_RequestAction($id, \'MailHookNewSecret\', 0);'
                                ]
                            ]
                        ],
                        [
                            'type'    => 'PasswordTextBox',
                            'name'    => 'MailHookSigningKey',
                            'width'   => '400px',
                            'caption' => $this->Translate('Mailgun HTTP webhook signing key (verifies every delivery)')
                        ],
                        [
                            'type'    => 'Label',
                            'name'    => 'MailHookSetup',
                            'caption' => $teile['hinweis']
                        ],
                        [
                            // Bewusst ein normales Eingabefeld: aus einer Beschriftung laesst
                            // sich nichts markieren, und ein ausgegrautes Feld ebenso wenig.
                            // Aenderungen daran sind folgenlos — der Inhalt wird bei jedem
                            // Aufbau neu berechnet und gehoert zu keiner Eigenschaft.
                            'type'      => 'ValidationTextBox',
                            'name'      => 'MailHookNotifyUrl',
                            'caption'   => $this->Translate('Address for Mailgun ("Forward" → Destination) — select and copy'),
                            'width'     => '600px',
                            'multiline' => true,
                            'value'     => $teile['url']
                        ]
                    ]
                ],
                $this->GetMailAddressList(),
                [
                    'type'    => 'Label',
                    'caption' => $this->Translate('Members without an entry get an address automatically. To switch mail off for one member, clear the address and press Apply.')
                ],
                [
                    'type'    => 'Button',
                    'caption' => $this->Translate('Generate receiving addresses'),
                    /* Die LEBENDE Liste mitreichen: sonst ersetzte der Knopf gerade
                       getippte Adressen durch den gespeicherten Stand. */
                    'onClick' => 'IPS_RequestAction($id, \'MailHookFillAddresses\', json_encode(iterator_to_array($MailAddresses)));'
                ],
                [
                    // Eigene Rueckmeldung direkt unter dem Knopf — die obere steht
                    // eine Tabelle weit weg.
                    'type'    => 'Label',
                    'name'    => 'MailAddressStatus',
                    'caption' => ''
                ],
                [
                    'type'    => 'NumberSpinner',
                    'name'    => 'MailHookMaxKB',
                    'minimum' => 64,
                    'width'   => '360px',
                    'caption' => $this->Translate('Maximum size per delivery (KB) — attachments come along, so allow a few MB')
                ],
                [
                    'type'    => 'Label',
                    'name'    => 'MailHookQueueInfo',
                    'caption' => $wartend === 0
                        ? $this->Translate('Queue is empty.')
                        : sprintf($this->Translate('%d message(s) waiting for analysis.'), $wartend)
                ]
            ]
        ];
    }

    /**
     * Adresstabelle des Webhook-Weges: erst das Mitglied, dann seine Adresse.
     *
     * Wie in der Postfach-Tabelle entstehen die Zeilen aus den Mitgliedern und
     * nicht aus dem Gespeicherten (`loadValuesFromConfiguration => false`) — die
     * Konsole wuerde sonst nach ZEILENNUMMER mischen. Deshalb braucht es hier
     * auch kein Hinzufuegen und kein Loeschen: Wer eine Adresse nicht will,
     * leert das Feld.
     */
    private function GetMailAddressList(): array
    {
        $zeilen = $this->MailAddressRows();

        return [
            'type'     => 'List',
            'name'     => 'MailAddresses',
            'caption'  => $this->Translate('Member → receiving address'),
            'rowCount' => max(2, count($zeilen)),
            'add'      => false,
            'delete'   => false,
            'loadValuesFromConfiguration' => false,
            'values'   => $zeilen,
            'columns'  => [
                [
                    'caption' => $this->Translate('Member'),
                    'name'    => 'Name',
                    'width'   => '160px',
                    'add'     => ''
                ],
                [
                    'caption' => $this->Translate('Recipient address'),
                    'name'    => 'Address',
                    'width'   => '280px',
                    'add'     => '',
                    'edit'    => ['type' => 'ValidationTextBox']
                ],
                [
                    'caption' => $this->Translate('Allowed senders (empty = every mail is analysed)'),
                    'name'    => 'SenderAllow',
                    'width'   => 'auto',
                    'add'     => '',
                    'edit'    => ['type' => 'ValidationTextBox']
                ],
                [
                    // Traegt die Zuordnung, gehoert aber nicht ins Bild.
                    'caption' => 'UserID',
                    'name'    => 'UserID',
                    'width'   => '10px',
                    'visible' => false,
                    'add'     => '',
                    'edit'    => ['type' => 'ValidationTextBox', 'visible' => false]
                ]
            ]
        ];
    }

    /**
     * Panel „Taegliches Briefing" — sitzt in den KI-Funktionen, weil es eine ist.
     *
     * In PHP gebaut und nicht in form.json: Die Auswahl „fuer wen" braucht die
     * Familienmitglieder als Optionen, und die stehen erst zur Laufzeit fest.
     */
    /**
     * Panel „Benachrichtigungen". Zeigt den Zustand und die drei Auslöser.
     *
     * Ein- und ausgeschaltet wird je Gerät in der Web-App (Glocke auf der
     * Übersicht) — hier steht nur, WAS eine Nachricht auslöst. Das ist die richtige
     * Trennung: Die Erlaubnis kann technisch nur der Browser des Geräts geben.
     */
    /**
     * „Personas bearbeiten": je Persona eine Zeile, je Anbieter eine Spalte.
     *
     * Die eingebauten Stimmen stehen in BriefingPersonas(); leer gelassene Zellen
     * heissen „wie eingebaut" und werden nicht gespeichert — so bleibt die Vorgabe
     * die Wahrheit, auch wenn sie sich in einer spaeteren Fassung aendert.
     *
     * Bei ElevenLabs kommen die Auswahlmoeglichkeiten aus dem Konto und nicht aus
     * einer festen Liste: die Kennungen sind kontoeigen. Sie stammen aus dem letzten
     * „Stimmen des Kontos abrufen" (Rubrik „Meine Stimmen"). Vor dem ersten Abruf
     * bleibt die Spalte leer und nennt den Grund — eine Auswahl mit erfundenen
     * Kennungen waere schlimmer als keine.
     */
    /**
     * Spalten der Personas-Liste. Eigene Methode, weil sie an ZWEI Stellen
     * gebraucht werden: beim Bau des Formulars und beim Nachziehen, nachdem die
     * ElevenLabs-Stimmen abgerufen wurden. Zwei Kopien waeren zwei Staende.
     */
    private function GetPersonaVoiceColumns(): array
    {
        $openai = [];
        foreach (self::TTS_OPENAI_VOICES as $v) {
            $openai[] = ['caption' => $v, 'value' => $v];
        }
        $azure = [];
        foreach (self::TTS_AZURE_GERMAN_VOICES as $v) {
            // Ohne den Vorsatz „de-DE-" und das Anhaengsel „Neural" liest sich die
            // Spalte als Namensliste; gespeichert wird die vollstaendige Kennung.
            $azure[] = ['caption' => str_replace(['de-DE-', 'Neural'], '', $v), 'value' => $v];
        }
        $eleven = [];
        foreach ($this->TtsElevenCachedVoices() as $v) {
            $eleven[] = [
                'caption' => $v['name'] . ($v['info'] !== '' ? ' (' . $v['info'] . ')' : ''),
                'value'   => $v['id'],
            ];
        }
        /* Polly wie ElevenLabs und nicht wie OpenAI oder Azure: eine eingebaute
           Vorgabe je Persona gibt es nicht, und die Stimmen des Kontos stehen erst
           nach dem Abruf fest (welche Stimmen und welche Engines ein Konto kann,
           ist nicht allgemein bekannt). Ohne Zuordnung bleibt es leer, dann gilt
           die im Anbieter-Feld eingestellte Stimme. */
        $polly = [];
        foreach ($this->TtsPollyCachedVoices() as $v) {
            $polly[] = ['caption' => (string)$v['name'], 'value' => (string)$v['id']];
        }
        // Gemini wie Azure: eine feste Liste, eine eingebaute Stimme je Persona.
        $gemini = [];
        foreach (self::TTS_GEMINI_VOICES as $name => $art) {
            $gemini[] = ['caption' => $name . ' (' . $this->Translate($art) . ')', 'value' => $name];
        }

        // „Wie eingebaut" muss waehlbar BLEIBEN, sonst kann man eine Aenderung nicht
        // zurueknehmen. Steht bewusst oben.
        $wieEingebaut = ['caption' => $this->Translate('— as built in —'), 'value' => ''];
        array_unshift($openai, $wieEingebaut);
        array_unshift($azure, $wieEingebaut);
        array_unshift($gemini, $wieEingebaut);
        $wieOben = ['caption' => $this->Translate('— the voice set above —'), 'value' => ''];
        array_unshift($eleven, $wieOben);
        array_unshift($polly, $wieOben);

        return [
            ['caption' => $this->Translate('Persona'), 'name' => 'persona', 'width' => '170px'],
            ['caption' => $this->Translate('Built in'), 'name' => 'vorgabe', 'width' => '200px'],
            ['caption' => 'OpenAI', 'name' => 'openai', 'width' => '160px',
             'edit' => ['type' => 'Select', 'options' => $openai]],
            ['caption' => 'Azure', 'name' => 'azure', 'width' => '200px',
             'edit' => ['type' => 'Select', 'options' => $azure]],
            ['caption' => 'ElevenLabs', 'name' => 'eleven', 'width' => '220px',
             'edit' => ['type' => 'Select', 'options' => $eleven]],
            ['caption' => 'Amazon Polly', 'name' => 'polly', 'width' => '200px',
             'edit' => ['type' => 'Select', 'options' => $polly]],
            ['caption' => 'Gemini', 'name' => 'gemini', 'width' => '200px',
             'edit' => ['type' => 'Select', 'options' => $gemini]],
            // KEINE unsichtbare Schluessel-Spalte mehr: Symcon schreibt die Werte
            // unsichtbarer Spalten nicht mit, die Zeilen kamen ohne `tone` zurueck.
            // Die Zuordnung laeuft jetzt ueber die Reihenfolge (siehe
            // BriefingVoiceMap) — der Schluessel steht trotzdem in den Werten, falls
            // Symcon ihn doch einmal durchreicht.
        ];
    }

    /** Zeile unter der Liste: leer heisst „erst abrufen", sonst die Anzahl. */
    private function GetPersonaVoiceHint(): string
    {
        $eleven = count($this->TtsElevenCachedVoices());
        $polly  = count($this->TtsPollyCachedVoices());
        // Beide Spalten haengen an einem Abruf beim Anbieter — und beide sind ohne
        // ihn leer. Der Hinweis nennt deshalb beide Staende, nicht nur einen.
        $teile = [];
        $teile[] = $eleven === 0
            ? $this->Translate('The ElevenLabs column is empty: press "List voices of the account" under the speech provider first — the voices of an account are not generally known, they have to be fetched. Only voices from "My Voices" are offered.')
            : sprintf($this->Translate('ElevenLabs: %d voices from "My Voices" available.'), $eleven);
        $teile[] = $polly === 0
            ? $this->Translate('The Amazon Polly column is empty until the voices of the account have been fetched under the speech provider.')
            : sprintf($this->Translate('Amazon Polly: %d German voices available.'), $polly);
        return implode(' ', $teile);
    }

    /**
     * Nach dem Abruf die Auswahl im Personen-Editor nachziehen. Die Spalten
     * entstehen beim Bau des Formulars; ohne diesen Aufruf bliebe die schon
     * gezeichnete Liste auf dem alten Stand, und der Abruf schiene wirkungslos.
     */
    private function RefreshPersonaVoicePicker(): void
    {
        $cfg = json_decode((string)@IPS_GetConfiguration($this->InstanceID), true);
        if (!is_array($cfg) || !array_key_exists('BriefingVoices', $cfg)) {
            return;   // Den Editor gibt es vor dem naechsten Kernel-Neustart nicht.
        }
        $this->UpdateFormField('BriefingVoices', 'columns', (string)json_encode(
            $this->GetPersonaVoiceColumns(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $this->UpdateFormField('PersonaVoiceHint', 'caption', $this->GetPersonaVoiceHint());
    }

    private function GetPersonaEditor(): array
    {
        // Vor dem Kernel-Neustart gibt es die Property nicht; ein Listenfeld darauf
        // liesse „Uebernehmen" scheitern. Dann nur der Hinweis (Muster wie oben).
        $cfg = json_decode((string)@IPS_GetConfiguration($this->InstanceID), true);
        if (!is_array($cfg) || !array_key_exists('BriefingVoices', $cfg)) {
            return [
                'type'    => 'Label',
                'caption' => $this->Translate('The persona editor appears after the next Symcon restart — it is a new setting, and those only exist once the kernel has loaded the module again.')
            ];
        }

        // Zeilen: immer ALLE Personas, mit dem gespeicherten Stand gefuellt. Eine
        // fehlende Zeile waere sonst eine Persona, die man nicht einstellen kann.
        $stand = json_decode((string)($cfg['BriefingVoices'] ?? '[]'), true);
        $nach  = [];
        foreach (is_array($stand) ? $stand : [] as $z) {
            if (is_array($z) && trim((string)($z['tone'] ?? '')) !== '') {
                $nach[(string)$z['tone']] = $z;
            }
        }
        $zeilen = [];
        foreach ($this->BriefingPersonas() as $p) {
            $z = $nach[$p['key']] ?? [];
            $zeilen[] = [
                'tone'    => $p['key'],
                'persona' => $this->Translate($p['caption']),
                'openai'  => (string)($z['openai'] ?? ''),
                'azure'   => (string)($z['azure'] ?? ''),
                'eleven'  => (string)($z['eleven'] ?? ''),
                'polly'   => (string)($z['polly'] ?? ''),
                'gemini'  => (string)($z['gemini'] ?? ''),
                // Die eingebauten Stimmen als Anzeige daneben: sonst sieht man bei
                // „wie eingebaut" nicht, WAS eingebaut ist.
                'vorgabe' => $p['openai'] . ' / ' . str_replace(['de-DE-', 'Neural'], '', $p['azure'])
                    . ' / ' . $p['gemini'],
            ];
        }

        return [
            'type'    => 'PopupButton',
            'caption' => $this->Translate('Edit personas'),
            'popup'   => [
                'caption' => $this->Translate('Voice per persona and provider'),
                'items'   => [
                    [
                        'type'    => 'Label',
                        'caption' => $this->Translate('One row per persona, one column per provider. An empty cell means the built-in voice — the column "Built in" shows which that is (OpenAI / Azure). Only the provider currently selected above is actually used; the other columns are kept for a later switch.')
                    ],
                    [
                        'type'    => 'List',
                        'name'    => 'BriefingVoices',
                        'rowCount' => count($zeilen),
                        'add'     => false,
                        'delete'  => false,
                        'columns' => $this->GetPersonaVoiceColumns(),
                        'values'  => $zeilen
                    ],
                    [
                        'type'    => 'Label',
                        // Name, damit der Abruf ihn mit nachziehen kann — sonst
                        // stuende hier weiter „erst abrufen", waehrend die Spalte
                        // daneben schon gefuellt ist.
                        'name'    => 'PersonaVoiceHint',
                        'caption' => $this->GetPersonaVoiceHint()
                    ],
                ]
            ]
        ];
    }

    private function GetPushPanel(): array
    {
        $einleitung = [
            'type'    => 'Label',
            'caption' => $this->Translate("Notifications reach the web app even when it is closed — on the phone, on the tablet, on the computer.\n\nSwitched on per device: open the web app, tap the bell on the overview and allow notifications. On an iPhone the web app has to be added to the home screen first; Apple only allows notifications for an installed web app.")
        ];

        // Felder auf Eigenschaften, die es noch nicht gibt, lassen „Uebernehmen"
        // scheitern — sie entstehen in Create() und damit erst beim naechsten
        // Kernel-Start. Bis dahin ein Hinweis statt eines Formulars, das die Eingabe
        // schluckt.
        $cfg = json_decode((string)@IPS_GetConfiguration($this->InstanceID), true);
        if (!is_array($cfg) || !array_key_exists('PushOnTaskDue', $cfg)) {
            return [
                'type'     => 'ExpansionPanel',
                'caption'  => $this->Translate('Notifications'),
                'expanded' => false,
                'items'    => [
                    $einleitung,
                    [
                        'type'    => 'Label',
                        'caption' => $this->Translate('The switches for what triggers a notification appear after the next Symcon restart — they are new settings, and those only exist once the kernel has loaded the module again.')
                    ],
                ],
            ];
        }

        $abos = $this->PushSubscriptions();
        $schluessel = $this->PushPublicKey();
        return [
            'type'     => 'ExpansionPanel',
            'caption'  => $this->Translate('Notifications'),
            'expanded' => false,
            // Zwei Themen, denn es sind zwei voneinander unabhaengige Wege: Web Push
            // geht an die Geraete, die sich selbst angemeldet haben, und
            // VISU_PostNotification an EINE Symcon-Visualisierung. Sie teilen weder
            // Schalter noch Empfaenger — nebeneinander in einer Liste sah das aus wie
            // ein Weg mit vielen Einstellungen.
            'items'    => [
                [
                    'type'    => 'Label',
                    'bold'    => true,
                    'caption' => $this->Translate('1. Web app notifications')
                ],
                $einleitung,
                [
                    'type'    => 'Label',
                    'caption' => $schluessel === ''
                        // Ohne Schluessel geht gar nichts, und der Grund steht dann im
                        // Meldungsprotokoll — hier nur der Hinweis darauf.
                        ? $this->Translate('No key for notifications could be created. See the message log.')
                        : sprintf(
                            $this->Translate('Devices with notifications switched on: %d'),
                            count($abos)
                        )
                ],
                [
                    'type'    => 'CheckBox',
                    'name'    => 'PushOnTaskDue',
                    'caption' => $this->Translate('When a task becomes due (uses the reminder set on the task)')
                ],
                [
                    'type'    => 'CheckBox',
                    'name'    => 'PushOnBriefing',
                    'caption' => $this->Translate('When the daily briefing has been written')
                ],
                [
                    'type'    => 'CheckBox',
                    'name'    => 'PushOnMailProposal',
                    'caption' => $this->Translate('When the mail analysis has found appointments or tasks')
                ],
                [
                    'type'    => 'CheckBox',
                    'name'    => 'PushOnHomework',
                    'caption' => $this->Translate('In the evening, when a child still has homework for tomorrow')
                ],
                [
                    'type'    => 'SelectTime',
                    'name'    => 'PushHomeworkTime',
                    'caption' => $this->Translate('Evening reminder (homework, exams) at')
                ],
                [
                    'type'    => 'Label',
                    'caption' => $this->Translate('The homework reminder comes once per child and day, only if something is still open and only if there is school tomorrow.')
                ],
                [
                    'type'    => 'Label',
                    'caption' => $this->Translate('At the same time comes the reminder of an exam tomorrow — switched in the WebUntis section.')
                ],
                [
                    'type'    => 'Label',
                    'caption' => $this->Translate('A task reminder goes to the devices of the member it is assigned to, plus every device that is not assigned to anyone. Assign a device in the web app under the bell.')
                ],
                [
                    'type'  => 'RowLayout',
                    'items' => [
                        [
                            'type'     => 'Button',
                            'caption'  => $this->Translate('Send a test notification to all devices'),
                            'confirm'  => $this->Translate('Every device with notifications switched on will receive a test notification. Continue?'),
                            'onClick'  => 'IPS_RequestAction($id, \'PushTestAll\', 0);'
                        ],
                        [
                            // Messnachricht: klaert am Geraet, welche Bausteine iOS
                            // wirklich anzeigt (Bild, Knoepfe, eigenes Symbol, langer
                            // Text). Die Berichte im Netz widersprechen sich.
                            'type'     => 'Button',
                            'caption'  => $this->Translate('Test with all extras'),
                            'confirm'  => $this->Translate('Sends one notification carrying an image, buttons, an icon and a long text — to see what this device actually shows. Continue?'),
                            'onClick'  => 'IPS_RequestAction($id, \'PushTestFull\', 0);'
                        ],
                    ]
                ],
                [
                    'type'    => 'Label',
                    'name'    => 'PushStatus',
                    'caption' => ' '
                ],
                [
                    'type'    => 'Label',
                    'bold'    => true,
                    'caption' => $this->Translate('2. Visualization notifications')
                ],
                // Bewusst ohne Erklaertexte (Wunsch vom 22.08.2026): Ueberschrift und
                // Feld. Was dieser Weg tut, sagt die Ueberschrift; was ohne Instanz
                // passiert, steht im Kommentar von CalNotifyReminder.
                [
                    'type'     => 'SelectInstance',
                    'name'     => 'CalNotifyVisuID',
                    'width'    => '600px',
                    // Nur die Kachel-Visualisierung versteht VISU_PostNotification;
                    // jede andere Instanz liesse den Erinnerungs-Timer werfen.
                    'validModules' => ['{B5B875BB-9B76-45FD-4E67-2607E45B3AC4}'],
                    'caption'  => $this->Translate('Visualization instance')
                ],
            ],
        ];
    }

    private function GetBriefingPanel(): array
    {
        // Felder auf Eigenschaften, die es noch nicht gibt, lassen „Uebernehmen"
        // scheitern — sie entstehen in Create() und damit erst beim naechsten
        // Kernel-Start. Bis dahin ein Hinweis statt eines Formulars, das die
        // Eingabe schluckt.
        $cfg = json_decode((string)@IPS_GetConfiguration($this->InstanceID), true);
        if (!is_array($cfg) || !array_key_exists('BriefingEnabled', $cfg)) {
            return [
                'type'     => 'ExpansionPanel',
                'caption'  => $this->Translate('Daily briefing'),
                'expanded' => false,
                'items'    => [[
                    'type'    => 'Label',
                    'caption' => $this->Translate('The briefing settings appear after the next Symcon restart — they are new settings, and those only exist once the kernel has loaded the module again.')
                ]]
            ];
        }

        // Leer ist die Vorgabe und heisst: an die ganze Familie. Vorher stand hier
        // „wie in der Web-App eingestellt" — und das fiel heimlich auf EINE Person
        // zurueck, die dann alle anderen mitlesen mussten.
        $wer = [['caption' => $this->Translate('— the whole family —'), 'value' => '']];
        foreach ($this->LoadUsers() as $u) {
            $wer[] = ['caption' => $u['name'], 'value' => $u['id']];
        }

        return [
            'type'     => 'ExpansionPanel',
            'caption'  => $this->Translate('Daily briefing'),
            'expanded' => false,
            'items'    => [
                [
                    'type'    => 'Label',
                    'caption' => $this->Translate("Once a day the AI writes a short text for the dashboard: what is on today, which tasks are due, who has a birthday. It is generated once and then only read — so opening the app never waits for the AI.\n\nIt uses today's appointments, the tasks due today, what is still left over from the days before, and the family members' data. Nothing is created automatically; the text is just a text.")
                ],
                [
                    'type'    => 'CheckBox',
                    'name'    => 'BriefingEnabled',
                    'caption' => $this->Translate('Show a daily briefing on the dashboard')
                ],
                // Anbieter und Schluessel der Stimme: ein eigener Klapp-Bereich, der
                // zugeklappt eine Zeile braucht statt dreizehn Felder. Erst nach
                // einem Kernel-Neustart vorhanden — bis dahin gaebe „Uebernehmen"
                // auf diese Eigenschaften einen Fehler.
                ...(array_key_exists('TtsProvider', (array)$cfg) ? [$this->GetTtsProviderPanel((array)$cfg)] : []),
                [
                    'type'    => 'Select',
                    'name'    => 'BriefingUserID',
                    'width'   => '400px',
                    'caption' => $this->Translate('Written for'),
                    'options' => $wer
                ],
                [
                    'type'    => 'Select',
                    'name'    => 'BriefingTone',
                    'width'   => '400px',
                    'caption' => $this->Translate('Tone'),
                    'options' => [
                        ['caption' => $this->Translate('Matter-of-fact'),   'value' => 'neutral'],
                        ['caption' => $this->Translate('Formal'),           'value' => 'formal'],
                        ['caption' => $this->Translate('Butler'),           'value' => 'butler'],
                        ['caption' => $this->Translate('Funny'),            'value' => 'funny'],
                        ['caption' => $this->Translate('Drill sergeant'),   'value' => 'drill'],
                        ['caption' => $this->Translate('Motivational coach'), 'value' => 'coach'],
                        ['caption' => $this->Translate('Whiner'),            'value' => 'jammerlappen'],
                        ['caption' => $this->Translate('Teen slang'),         'value' => 'digga']
                    ]
                ],
                ...(array_key_exists('BriefingStyle', (array)$cfg) ? [
                    [
                        'type'    => 'Select',
                        'name'    => 'BriefingStyle',
                        'width'   => '400px',
                        'caption' => $this->Translate('Length'),
                        'options' => [
                            ['caption' => $this->Translate('Detailed — flowing text about the day'), 'value' => 'detailed'],
                            ['caption' => $this->Translate('Compact — short announcement'), 'value' => 'compact'],
                        ]
                    ],
                    [
                        'type'    => 'Label',
                        'caption' => $this->Translate('Compact keeps a fixed order: a short greeting, then the appointments and tasks in brief, then how long each child has school, and at the end how many items are on the shopping list. Detailed writes flowing text as before and mentions the school times as well. They come from the Timetable module — without it that part is simply left out. The tone still applies, but brevity wins.')
                    ],
                ] : []),
                $this->GetPersonaEditor(),
                [
                    'type'    => 'SelectTime',
                    'name'    => 'BriefingTime',
                    'caption' => $this->Translate('Generate at')
                ],
                ...(array_key_exists('BriefingAudioEnabled', (array)$cfg) ? [
                    [
                        'type'    => 'CheckBox',
                        'name'    => 'BriefingAudioEnabled',
                        'caption' => $this->Translate('Read the briefing aloud')
                    ],
                ] : []),
                // Erst nach einem Kernel-Neustart vorhanden — bis dahin wuerde ein
                // „Uebernehmen" auf diese Felder scheitern (siehe oben).
                ...(array_key_exists('BriefingPreviewEnabled', (array)$cfg) ? [
                    [
                        'type'    => 'CheckBox',
                        'name'    => 'BriefingPreviewEnabled',
                        'caption' => $this->Translate('Show tomorrow\'s briefing in the evening')
                    ],
                    [
                        'type'    => 'SelectTime',
                        'name'    => 'BriefingPreviewFrom',
                        'caption' => $this->Translate('From this time on, show tomorrow instead of today')
                    ],
                ] : [
                    [
                        'type'    => 'Label',
                        'caption' => $this->Translate('The evening preview for tomorrow appears after the next Symcon restart — it brings new settings, and those only exist once the kernel has loaded the module again.')
                    ],
                ]),
                [
                    'type'  => 'RowLayout',
                    'items' => [
                        [
                            'type'    => 'Button',
                            'caption' => $this->Translate('Generate briefing now'),
                            'onClick' => 'IPS_RequestAction($id, \'BriefingNow\', 0);'
                        ],
                        [
                            // Zeigt nur an, legt nichts ab: Der abgelegte Stand gilt fuer
                            // heute, und die Apps zeigen ihn als das Briefing des Tages.
                            'type'    => 'Button',
                            'caption' => $this->Translate('Preview for tomorrow'),
                            'onClick' => 'IPS_RequestAction($id, \'BriefingPreviewTomorrow\', 0);'
                        ]
                    ]
                ],
                [
                    // Zeigt nach dem Knopf das Ergebnis — bewusst ein Label und kein
                    // echo: eine Ausgabe aus RequestAction meldet Symcon als
                    // Skriptfehler samt Dateiname und Zeilennummer.
                    'type'    => 'Label',
                    'name'    => 'BriefingStatus',
                    'caption' => $this->BriefingText()
                ]
            ]
        ];
    }

    private function GetCalDAVFormElements(): array
    {
        return [
            'type' => 'ExpansionPanel',
            'caption' => $this->Translate('CalDAV'),
            'items' => [
                [
                    'type' => 'ValidationTextBox',
                    'name' => 'CalDAVServerURL',
                    'caption' => $this->Translate('Server URL'),
                    'width' => '400px'
                ],
                [
                    'type' => 'ValidationTextBox',
                    'name' => 'CalDAVUsername',
                    'caption' => $this->Translate('Username'),
                    'width' => '250px'
                ],
                [
                    'type' => 'PasswordTextBox',
                    'name' => 'CalDAVPassword',
                    'caption' => $this->Translate('Password'),
                    'width' => '250px'
                ],
                [
                    'type' => 'Button',
                    'caption' => $this->Translate('Test Connection'),
                    'onClick' => 'echo TGW_CalDAVTestConnection($id);'
                ]
            ]
        ];
    }

    /**
     * Uebernehmen NACH dem laufenden Aufruf anstossen.
     *
     * Eine Selbstheilung, die eine Eigenschaft schreibt, muss sie auch wirksam
     * machen — und das geht nur ueber IPS_ApplyChanges. Steht der Aufruf aber
     * INNERHALB von ApplyChanges, ist es ein Aufruf in sich selbst: Symcon 9.1
     * lehnt ihn ab und bricht das Uebernehmen ab („Instanz ist durch eine selbst
     * gestartete Operation belegt", Code -32603). Bis 9.0 lief es stillschweigend
     * durch, deshalb ist es lange nicht aufgefallen.
     *
     * Der Einmal-Timer legt das Uebernehmen hinter den laufenden Aufruf. Beim
     * zweiten Durchgang ist die Selbstheilung erledigt, sie schreibt nichts mehr
     * und stoesst auch nichts mehr an — es bleibt bei genau einer Wiederholung.
     *
     * Ein Ident fuer alle Aufrufer: laufen mehrere Selbstheilungen im selben
     * Durchgang, genuegt EIN nachgelagertes Uebernehmen fuer alle.
     *
     * Der Timer ruft IPS_ApplyChanges unmittelbar und nicht ueber eine eigene
     * Funktion — so braucht es dafuer keine oeffentliche Schnittstelle.
     */
    private function UebernehmenNachtragen(): void
    {
        $this->RegisterOnceTimer('UebernehmenNachtragen', 'IPS_ApplyChanges($_IPS[\'TARGET\']);');
    }

}
