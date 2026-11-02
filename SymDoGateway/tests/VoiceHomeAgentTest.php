<?php

declare(strict_types=1);

/**
 * Prüfstand: Geräte über Home Agent (02.11.2026).
 *
 * Teil 1: der Rechenkern (VoiceHomeAgentCalc) — Schemata, Raum-Vorgabe,
 * Antwort deuten. Teil 2: der Trait VoiceHomeAgent gegen eine Attrappe von
 * Home Agent (php -S auf einem freien Port): Header, Kinderzugang,
 * Schaltdeckel, Ruhe nach 401, Zählung. Teil 3: Riegel auf die Verdrahtung in
 * VoiceTools.php und Voice.php (Werkzeugliste, Riegel je Aufruf, Raum).
 *
 * Die Attrappe antwortet wie Home Agent 1.0 Build 269 (gemessen im Docker):
 * Token „gut" = voller Zugang, „kind" = „Nur abfragen", sonst 401.
 *
 *   php SymDoGateway/tests/VoiceHomeAgentTest.php
 */

$stubs = getenv('SYMCON_STUBS') ?: __DIR__ . '/../../../TileVisu-Raum-Titel-Kachel/tests/stubs';
if (!is_file($stubs . '/autoload.php')) {
    fwrite(STDERR, "Symcon-Stubs nicht gefunden unter $stubs — Pfad über SYMCON_STUBS setzen.\n");
    exit(2);
}
require_once $stubs . '/autoload.php';
require_once __DIR__ . '/../libs/VoiceHomeAgent.php';

IPS\Kernel::reset();

$fehler = 0;
$zahl = 0;
function pruefe(bool $ok, string $was): void
{
    global $fehler, $zahl;
    $zahl++;
    if (!$ok) {
        $fehler++;
        echo "  FEHLT: $was\n";
    }
}

// ── Teil 1: Rechenkern ──────────────────────────────────────────────────────
$roh = [
    ['name' => 'get_state', 'title' => 'Abfragen', 'annotations' => ['readOnlyHint' => true], '_meta' => ['x' => 1],
     'description' => 'Zustand', 'inputSchema' => ['type' => 'object', 'properties' => ['room' => ['type' => 'string']], 'additionalProperties' => false]],
    ['name' => 'show_chart', 'description' => 'Diagramm', 'inputSchema' => ['type' => 'object']],
    ['name' => 'run_scene', 'description' => 'Szene', 'inputSchema' => []],
];
$w = VoiceHomeAgentCalc::Werkzeuge($roh);
pruefe(array_column($w, 'name') === ['get_state', 'run_scene'], 'nur get_state/set_state/run_scene, show_chart fällt weg');
pruefe(array_keys($w[0]) === ['type', 'name', 'description', 'parameters'], 'title, annotations, _meta entfernt');
pruefe($w[0]['parameters']['additionalProperties'] === false, 'Schema bleibt unverändert');
pruefe(json_encode($w[1]['parameters']) === '{"type":"object","properties":{}}', 'leere properties gehen als Objekt');

pruefe(VoiceHomeAgentCalc::MitRaum(['type' => 'light', 'command' => 'on', 'name' => null], 'Küche')
    === ['type' => 'light', 'command' => 'on', 'room' => 'Küche'], 'ohne Eingrenzung gilt der Raum des Sprachgeräts, null fällt weg');
pruefe(VoiceHomeAgentCalc::MitRaum(['name' => 'Stehlampe'], 'Küche') === ['name' => 'Stehlampe'], 'mit Namen kein Raum');
pruefe(VoiceHomeAgentCalc::MitRaum(['floor' => 'OG'], 'Küche') === ['floor' => 'OG'], 'mit Etage kein Raum');
pruefe(VoiceHomeAgentCalc::MitRaum(['room' => 'all'], 'Küche') === ['room' => 'all'], 'room=all bleibt (ganzes Haus)');
pruefe(VoiceHomeAgentCalc::MitRaum(['type' => 'light'], ' ') === ['type' => 'light'], 'ohne Profilraum unverändert');

$ok = ['jsonrpc' => '2.0', 'id' => 1, 'result' => ['content' => [['type' => 'text', 'text' => "1 Gerät\nKüche | Licht | light | an"]], 'isError' => false]];
pruefe(VoiceHomeAgentCalc::Antwort(200, $ok) === ['ok' => true, 'code' => '', 'text' => "1 Gerät\nKüche | Licht | light | an"], 'Text aus content');
$abs = $ok;
$abs['result']['isError'] = true;
pruefe(VoiceHomeAgentCalc::Antwort(200, $abs)['ok'] === false && VoiceHomeAgentCalc::Antwort(200, $abs)['code'] === '', 'isError = fachliche Absage mit Text');
pruefe(VoiceHomeAgentCalc::Antwort(200, ['error' => ['code' => -32602, 'message' => 'Unknown tool: set_state. Available: get_state']])['code'] === 'nicht_erlaubt', 'Nur-abfragen-Zugang → nicht_erlaubt');
pruefe(VoiceHomeAgentCalc::Antwort(200, ['error' => ['code' => -32602, 'message' => 'Invalid params']])['code'] === 'homeagent_abgelehnt', 'anderer RPC-Fehler → abgelehnt');
foreach ([401 => 'homeagent_token', 429 => 'homeagent_gesperrt', 503 => 'homeagent_inaktiv', 0 => 'homeagent_nicht_erreichbar', 500 => 'homeagent_nicht_erreichbar'] as $s => $code) {
    pruefe(VoiceHomeAgentCalc::Antwort($s, null)['code'] === $code, "HTTP $s → $code");
}
pruefe(VoiceHomeAgentCalc::Antwort(200, null)['code'] === 'homeagent_nicht_erreichbar', 'kaputtes JSON → nicht erreichbar');

pruefe(VoiceHomeAgentCalc::Sag(true, 'kurz') === ['ok' => true, 'sag' => 'kurz'], 'kurzer Text ganz in sag');
$lang = VoiceHomeAgentCalc::Sag(true, "40 Geräte\n" . implode("\n", array_fill(0, 40, 'Wohnzimmer | Deckenlampe | light | aus')));
pruefe($lang['sag'] === '40 Geräte' && count($lang['zeilen']) === 40, 'langer Text: Anzahl in sag, Rest als Zeilen');

$a = VoiceHomeAgentCalc::Anweisung("Du steuerst\n ein Smart Home.", 'Küche', true);
pruefe(str_contains($a, 'Hinweise der Gerätesteuerung: Du steuerst ein Smart Home.'), 'Server-Anweisung einzeilig übernommen');
pruefe(str_contains($a, 'nur abfragen') && str_contains($a, '„Küche"') && str_contains($a, 'room auf "all"'), 'Nur-abfragen- und Raumzeile');
pruefe(!str_contains(VoiceHomeAgentCalc::Anweisung('', '', false), 'Raum „'), 'ohne Raum keine Raumzeile');

// ── Teil 2: Trait gegen eine Attrappe ──────────────────────────────────────
$dir = sys_get_temp_dir() . '/symdo-ha-' . getmypid();
@mkdir($dir);
$log = $dir . '/anfragen.jsonl';
file_put_contents($dir . '/router.php', <<<'PHP'
<?php
$h = array_change_key_case(getallheaders(), CASE_LOWER);
$raw = (string)file_get_contents('php://input');
$body = json_decode($raw, true);
file_put_contents(__DIR__ . '/anfragen.jsonl', json_encode(['uri' => $_SERVER['REQUEST_URI'], 'h' => $h, 'body' => $body, 'raw' => $raw]) . "\n", FILE_APPEND);
header('Content-Type: application/json');
$token = preg_replace('/^Bearer /', '', $h['authorization'] ?? '');
if (!in_array($token, ['gut', 'kind'], true)) { http_response_code(401); echo '{"error":"Missing or invalid bearer token"}'; return; }
$werkzeuge = [['name' => 'get_state', 'title' => 'x', 'description' => 'Zustand', 'inputSchema' => ['type' => 'object', 'properties' => ['room' => ['type' => 'string']]]]];
if ($token === 'gut') {
    $werkzeuge[] = ['name' => 'set_state', 'description' => 'Schalten', 'inputSchema' => ['type' => 'object', 'properties' => ['command' => ['type' => 'string']]]];
}
$werkzeuge[] = ['name' => 'show_chart', 'description' => 'Bild', 'inputSchema' => ['type' => 'object']];
$antwort = function (array $m) use ($werkzeuge, $token) {
    $r = ['jsonrpc' => '2.0', 'id' => $m['id'] ?? null];
    switch ($m['method'] ?? '') {
        case 'initialize': $r['result'] = ['protocolVersion' => '2025-11-25', 'instructions' => 'Antworte kurz.']; break;
        case 'tools/list': $r['result'] = ['tools' => $werkzeuge]; break;
        case 'tools/call':
            $n = $m['params']['name'] ?? '';
            if (!in_array($n, array_column($werkzeuge, 'name'), true)) { $r['error'] = ['code' => -32602, 'message' => 'Unknown tool: ' . $n]; break; }
            $raum = $m['params']['arguments']['room'] ?? '-';
            $r['result'] = ['content' => [['type' => 'text', 'text' => $n === 'set_state' ? "1 von 1 Geräten sind jetzt an (room=$raum)." : "1 Gerät gefunden (room=$raum)."]], 'isError' => false];
            break;
    }
    return $r;
};
echo json_encode(array_is_list($body) ? array_map($antwort, $body) : $antwort($body));
PHP);
$port = 0;
$sock = stream_socket_server('tcp://127.0.0.1:0');
$port = (int)substr(strrchr(stream_socket_get_name($sock, false), ':'), 1);
fclose($sock);
$server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $dir . '/router.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) {
    usleep(100000);
}
register_shutdown_function(static function () use ($server, $dir): void {
    proc_terminate($server);
    array_map('unlink', glob($dir . '/*') ?: []);
    @rmdir($dir);
});
$anfragen = static function () use ($log): array {
    return is_file($log) ? array_map(static fn(string $z): array => json_decode($z, true), file($log, FILE_IGNORE_NEW_LINES)) : [];
};

/** Home Agent selbst: nur die Modul-GUID zählt für VoiceHaInstanz. */
class HaAttrappe extends IPSModuleStrict
{
}

/** Das Gateway auf den Trait reduziert; die Voice.php-Helfer in Kurzform. */
class HaHarness extends IPSModuleStrict
{
    use VoiceHomeAgent;

    public static string $basis = '';
    public bool $deckelOffen = true;
    public int $gezaehlt = 0;
    /** @var list<string> */
    public array $protokoll = [];
    /** @var array<string,string> */
    public array $personas = ['k1' => 'child', 'p1' => 'father'];

    public function Create(): void
    {
        parent::Create();
        $this->RegisterPropertyInteger('VoiceDeviceBackend', 1);
        $this->RegisterPropertyInteger('VoiceHomeAgentID', 0);
        $this->RegisterPropertyString('VoiceHomeAgentToken', '');
        $this->RegisterPropertyString('VoiceHomeAgentTokenKids', '');
    }

    protected function VoiceHaBasis(): string
    {
        return self::$basis;
    }

    private function VoicePersona(string $userId): string
    {
        return $this->personas[$userId] ?? '';
    }

    private function VoiceGeraeteDeckelOffen(): bool
    {
        return $this->deckelOffen;
    }

    private function VoiceGeraeteZaehlen(): void
    {
        $this->gezaehlt++;
    }

    private function VoiceNameVon(string $userId): string
    {
        return $userId === 'p1' ? 'Papa' : '';
    }

    private function VoiceErr(string $code, string $message): array
    {
        return ['ok' => false, 'error' => ['code' => $code, 'message' => $message], 'sag' => $message];
    }

    protected function LogMessage(string $Message, int $Type): bool
    {
        $this->protokoll[] = $Message;
        return true;
    }

    public function pListe(string $token, int $instanz = -1): array
    {
        $this->voiceHaMemo = [];
        return $this->VoiceHaListe($token, $instanz);
    }

    public function pListeGemerkt(string $token): array
    {
        return $this->VoiceHaListe($token);
    }

    public function pAufruf(string $name, array $args, array $ctx): array
    {
        return $this->VoiceHaAufruf($name, $args, $ctx);
    }

    public function pPruefen(string $json): string
    {
        return $this->VoiceHaPruefen($json);
    }
}

HaHarness::$basis = 'http://127.0.0.1:' . $port;
$haId = IPS\ObjectManager::registerObject(1);
IPS\InstanceManager::createInstance($haId, ['ModuleID' => VoiceHomeAgentCalc::MODUL_GUID, 'ModuleName' => 'HaAttrappe', 'ModuleType' => 3, 'Class' => 'HaAttrappe']);
$fremd = IPS\ObjectManager::registerObject(1);
IPS\InstanceManager::createInstance($fremd, ['ModuleID' => '{00000000-0000-0000-0000-00000000DE03}', 'ModuleName' => 'HaAttrappe', 'ModuleType' => 3, 'Class' => 'HaAttrappe']);
$gw = IPS\ObjectManager::registerObject(1);
IPS\InstanceManager::createInstance($gw, ['ModuleID' => '{00000000-0000-0000-0000-00000000DE04}', 'ModuleName' => 'HaHarness', 'ModuleType' => 2, 'Class' => 'HaHarness']);
/** @var HaHarness $h */
$h = IPS\InstanceManager::getInstanceInterface($gw);
IPS_SetProperty($gw, 'VoiceHomeAgentID', $haId);
IPS_SetProperty($gw, 'VoiceHomeAgentToken', 'gut');
IPS_ApplyChanges($gw);

$l = $h->pListe('gut');
$erste = $anfragen()[0] ?? [];
pruefe($l['ok'] && array_column($l['werkzeuge'], 'name') === ['get_state', 'set_state'], 'tools/list: voller Zugang, show_chart gefiltert');
pruefe($l['anweisung'] === 'Antworte kurz.' && $l['nurLesen'] === false, 'Server-Anweisung aus initialize');
pruefe(($erste['uri'] ?? '') === '/hook/homeagent/' . $haId, 'Pfad /hook/homeagent/<ID>');
pruefe(array_is_list($erste['body'] ?? null) && count($erste['body']) === 2, 'initialize und tools/list als ein Stapel');
pruefe(($erste['h']['authorization'] ?? '') === 'Bearer gut', 'Token im Header');
pruefe(!isset($erste['h']['origin']) && !isset($erste['h']['x-forwarded-for']), 'kein Origin, kein X-Forwarded-For');
$vorher = count($anfragen());
$h->pListeGemerkt('gut');
pruefe(count($anfragen()) === $vorher, 'zweite Liste im selben Aufruf ohne neue Anfrage');
pruefe($h->pListe('kind')['nurLesen'] === true, 'Kinderzugang: nur lesen');
pruefe($h->pListe('gut', $fremd)['status'] === 0, 'fremde Instanz wird nicht angesprochen');

$r = $h->pAufruf('set_state', ['type' => 'light', 'command' => 'on'], ['userId' => 'p1', 'raum' => 'Küche']);
$letzte = $anfragen()[count($anfragen()) - 1];
pruefe($r === ['ok' => true, 'sag' => '1 von 1 Geräten sind jetzt an (room=Küche).'], 'set_state mit Raum des Sprachgeräts');
pruefe(($letzte['body']['params']['arguments'] ?? []) === ['type' => 'light', 'command' => 'on', 'room' => 'Küche'], 'Argumente samt Raum an Home Agent');
pruefe($h->gezaehlt === 1 && str_contains($h->protokoll[0] ?? '', 'set_state') && str_contains($h->protokoll[0] ?? '', 'von Papa'), 'Schaltung gezählt und protokolliert');
$h->pAufruf('get_state', [], ['userId' => 'p1']);
pruefe($h->gezaehlt === 1 && count($h->protokoll) === 1, 'Lesen zählt nicht');
pruefe(str_contains($anfragen()[count($anfragen()) - 1]['raw'] ?? '', '"arguments":{}'), 'leere Argumente als Objekt');

$r = $h->pAufruf('set_state', ['command' => 'on'], ['userId' => 'k1']);
pruefe(($r['ok'] ?? null) === true, 'Kind ohne Kinderzugang nutzt den Hauptzugang');
IPS_SetProperty($gw, 'VoiceHomeAgentTokenKids', 'kind');
IPS_ApplyChanges($gw);
$r = $h->pAufruf('set_state', ['command' => 'on'], ['userId' => 'k1']);
pruefe(($r['error']['code'] ?? '') === 'nicht_erlaubt', 'Kind mit Kinderzugang darf nicht schalten');
pruefe(($anfragen()[count($anfragen()) - 1]['h']['authorization'] ?? '') === 'Bearer kind', 'Kind fragt mit dem Kinder-Token');
pruefe(($h->pAufruf('get_state', [], ['userId' => 'k1'])['ok'] ?? null) === true, 'Kind darf abfragen');

$h->deckelOffen = false;
$vorher = count($anfragen());
$r = $h->pAufruf('run_scene', ['name' => 'Kino'], ['userId' => 'p1']);
pruefe(($r['error']['code'] ?? '') === 'geraete_deckel' && count($anfragen()) === $vorher, 'Schaltdeckel greift vor der Anfrage');
pruefe(($h->pAufruf('get_state', [], ['userId' => 'p1'])['ok'] ?? null) === true, 'Lesen trotz vollem Deckel');
$h->deckelOffen = true;

IPS_SetProperty($gw, 'VoiceHomeAgentToken', 'schlecht');
IPS_ApplyChanges($gw);
$r = $h->pAufruf('get_state', [], ['userId' => 'p1']);
pruefe(($r['error']['code'] ?? '') === 'homeagent_token', 'falsches Token → homeagent_token');
$vorher = count($anfragen());
$r = $h->pAufruf('get_state', [], ['userId' => 'p1']);
pruefe(($r['error']['code'] ?? '') === 'homeagent_token' && count($anfragen()) === $vorher, 'nach 401 fünf Minuten Ruhe (keine Selbstsperre bei Home Agent)');

$p = $h->pPruefen(json_encode(['id' => $haId, 'token' => 'gut', 'kids' => 'kind']));
pruefe(str_contains($p, 'get_state, set_state') && substr_count($p, 'OK') === 2, 'Verbindung prüfen mit Formularwerten');
pruefe(str_contains($h->pPruefen(json_encode(['id' => $fremd])), 'Home Agent'), 'Prüfen ohne passende Instanz');

// ── Teil 3: Verdrahtung ────────────────────────────────────────────────────
$tools = (string)file_get_contents(__DIR__ . '/../libs/VoiceTools.php');
$voice = (string)file_get_contents(__DIR__ . '/../libs/Voice.php');
pruefe(str_contains($tools, "if ((\$def['tor'] ?? '') === 'geraete' && (!\$geraete || \$ha)) {"), 'VoiceToolSpec: eigene Gerätewerkzeuge fallen mit Home Agent weg');
pruefe(str_contains($tools, "\$geraete = \$geraeteErlaubt && \$this->VoiceGeraeteOk();\n        \$ha = \$geraete && \$this->VoiceHaAktiv();"), 'VoiceToolSpec: Schalterlaubnis des Sprachgeräts gilt auch für die Schemata');
pruefe(str_contains($tools, "if (!isset(\$katalog[\$name]) || (\$ha && \$tor === 'geraete')) {"), 'VoiceRunTool: alte Gerätewerkzeuge mit Home Agent gesperrt');
pruefe(str_contains($tools, "if (\$tor === 'geraete' || \$tor === 'homeagent') {"), 'VoiceRunTool: Riegel gilt auch für Home Agent');
pruefe(str_contains($tools, "'get_state', 'set_state', 'run_scene' => \$this->VoiceHaAufruf("), 'VoiceRunTool: Dispatch an Home Agent');
pruefe(str_contains($voice, "'tools'       => \$this->VoiceToolSpec(\$userId, \$geraete),")
    && str_contains($voice, "'werkzeuge'        => \$this->VoiceToolSpec(\$userId, (\$body['_geraete'] ?? true) !== false),"), 'Realtime und Live prägen mit Sprechendem und Schalterlaubnis');
pruefe(str_contains($voice, "\$ctx['raum'] = (string)(\$body['_raum'] ?? '');"), 'Werkzeugkontext trägt den Raum aus dem Profil');
pruefe(str_contains((string)file_get_contents(__DIR__ . '/../libs/voice-core.js'), 'set_state: 12000'), 'Browser-Kern: längere Frist für Home Agent');

echo $fehler === 0 ? "OK: $zahl Zusicherungen\n" : "$fehler von $zahl Zusicherungen verletzt\n";
exit($fehler === 0 ? 0 : 1);
