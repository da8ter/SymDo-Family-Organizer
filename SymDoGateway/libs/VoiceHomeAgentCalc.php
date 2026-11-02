<?php

declare(strict_types=1);

/**
 * Geräte über Home Agent (02.11.2026) — der reine Rechenkern, ohne Symcon.
 *
 * Home Agent (bumaas, Präfix HAGT) ist ein MCP-Server im selben Symcon. Das
 * Gateway fragt ihn per Loopback (VoiceHomeAgent.php) und reicht seine drei
 * Werkzeuge an das Sprachmodell durch. Hier steht, was sich ohne Netz prüfen
 * lässt: Schemata umbauen, den Raum des Sprachgeräts einsetzen, die Antwort
 * in das `sag`-Format des Sprachdialogs bringen.
 *
 * Gemessen an Home Agent 1.0 Build 269: Antwort ist JSON-RPC ohne Sitzung;
 * `content[0].text` ist ein fertiger deutscher Text, dessen erste Zeile die
 * Anzahl nennt; `isError` meldet „kein Treffer", „mehrdeutig", „nur lesbar".
 * Ein Zugang „Nur abfragen" kennt `set_state` nicht (-32602 Unknown tool).
 */
final class VoiceHomeAgentCalc
{
    /** Modul-GUID von Home Agent (module.json im Repo bumaas/HomeAgent). */
    public const MODUL_GUID = '{89E40AE0-BB2A-40B8-A16F-C9C5FFBFC09F}';

    /* Nur diese drei reichen wir durch, mit der `art` des Sprachdialogs.
       show_chart & Co. zeichnen in der Claude-App und sind hier nutzlos. */
    public const WERKZEUGE = ['get_state' => 'lesen', 'set_state' => 'steuern', 'run_scene' => 'steuern'];

    /** Ab hier wird der Text in Zeilen geliefert, damit VoiceCap kürzen kann. */
    private const SAG_MAX = 600;

    /**
     * tools/list → das `tools`-Feld von Realtime/Live. Unbekannte Werkzeuge
     * fallen weg; title, annotations und _meta versteht OpenAI nicht.
     *
     * @param array<int,mixed> $mcpTools
     * @return list<array<string,mixed>>
     */
    public static function Werkzeuge(array $mcpTools): array
    {
        $spec = [];
        foreach ($mcpTools as $t) {
            $name = is_array($t) ? (string)($t['name'] ?? '') : '';
            if (!isset(self::WERKZEUGE[$name])) {
                continue;
            }
            $schema = is_array($t['inputSchema'] ?? null) ? $t['inputSchema'] : [];
            $schema['type'] = 'object';
            // Leere properties gingen als [] statt {} zum Anbieter.
            if (!is_array($schema['properties'] ?? null) || $schema['properties'] === []) {
                $schema['properties'] = new \stdClass();
            }
            $spec[] = [
                'type'        => 'function',
                'name'        => $name,
                'description' => (string)($t['description'] ?? ''),
                'parameters'  => $schema,
            ];
        }
        return $spec;
    }

    /**
     * Den Raum des Sprachgeräts einsetzen, wenn das Modell nichts eingrenzt —
     * dieselbe Regel wie Home Agents Standardraum (greift nur, wenn room, name
     * und floor leer sind). `room=all` meint das ganze Haus und bleibt.
     *
     * @param array<string,mixed> $args
     * @return array<string,mixed>
     */
    public static function MitRaum(array $args, string $raum): array
    {
        $args = array_filter($args, static fn($v): bool => $v !== null);
        $raum = trim($raum);
        if ($raum === '') {
            return $args;
        }
        foreach (['room', 'name', 'floor'] as $feld) {
            if (trim((string)(is_scalar($args[$feld] ?? null) ? $args[$feld] : '')) !== '') {
                return $args;
            }
        }
        $args['room'] = $raum;
        return $args;
    }

    /**
     * Die HTTP-Antwort deuten. `code` ist leer bei Erfolg und bei einer
     * fachlichen Absage (isError: Home Agent hat einen Satz dafür); sonst ein
     * Fehlercode, für den das Gateway den übersetzten Satz setzt.
     *
     * @return array{ok:bool,code:string,text:string}
     */
    public static function Antwort(int $status, ?array $json): array
    {
        $fehler = match (true) {
            $status === 401 => 'homeagent_token',
            $status === 429 => 'homeagent_gesperrt',
            $status === 503 => 'homeagent_inaktiv',
            $status < 200 || $status >= 300 || $json === null => 'homeagent_nicht_erreichbar',
            default => '',
        };
        if ($fehler !== '') {
            return ['ok' => false, 'code' => $fehler, 'text' => ''];
        }
        if (is_array($json['error'] ?? null)) {
            $meldung = (string)($json['error']['message'] ?? '');
            // Zugang „Nur abfragen": das Werkzeug gibt es für ihn nicht.
            $code = str_starts_with($meldung, 'Unknown tool') ? 'nicht_erlaubt' : 'homeagent_abgelehnt';
            return ['ok' => false, 'code' => $code, 'text' => $meldung];
        }
        $teile = [];
        foreach (($json['result']['content'] ?? []) as $c) {
            if (is_array($c) && ($c['type'] ?? '') === 'text') {
                $teile[] = trim((string)($c['text'] ?? ''));
            }
        }
        $text = trim(implode("\n", array_filter($teile, static fn(string $s): bool => $s !== '')));
        return ['ok' => ($json['result']['isError'] ?? false) !== true, 'code' => '', 'text' => $text];
    }

    /**
     * Der Text als Antwort des Sprachdialogs. Kurz: alles in `sag`. Lang (viele
     * Geräte): `sag` ist die erste Zeile mit der Anzahl, der Rest steht als
     * Liste in `zeilen` — die kürzt VoiceCap von hinten.
     *
     * @return array<string,mixed>
     */
    public static function Sag(bool $ok, string $text): array
    {
        if (mb_strlen($text) <= self::SAG_MAX) {
            return ['ok' => $ok, 'sag' => $text];
        }
        $zeilen = explode("\n", $text);
        return ['ok' => $ok, 'sag' => (string)array_shift($zeilen), 'zeilen' => array_values($zeilen)];
    }

    /** Der Absatz für die Anweisung an das Modell. */
    public static function Anweisung(string $serverAnweisung, string $raum, bool $nurLesen): string
    {
        $zeilen = [];
        $server = trim(preg_replace('/\s+/u', ' ', $serverAnweisung) ?? '');
        if ($server !== '') {
            $zeilen[] = 'Hinweise der Gerätesteuerung: ' . mb_substr($server, 0, 1500);
        }
        $zeilen[] = 'Bei Geräten gilt: Lies und steuere sie NUR mit get_state, set_state und run_scene — auch Verbrauch, Leistung und Verlauf fragst du mit get_state ab (period, from, to). '
            . 'Gib die Begriffe des Nutzers in den Feldern weiter, rate keine Etage dazu. Meldet das Werkzeug mehrere Treffer, frag, welches gemeint ist, und rate nie. '
            . 'Zeitgesteuertes Schalten („in 10 Minuten", „jeden Tag um 7") kannst du nicht — sag das freundlich, statt sofort zu schalten.';
        if ($nurLesen) {
            $zeilen[] = 'Du darfst Geräte nur abfragen, nicht schalten. Wird das gewünscht, sag freundlich, dass du das nicht darfst.';
        }
        $raum = trim($raum);
        if ($raum !== '') {
            $zeilen[] = 'Du sprichst gerade über ein Sprachgerät im Raum „' . $raum . '". Ohne Raum, Etage oder Gerätenamen gilt dieses Zimmer; für das ganze Haus setze room auf "all".';
        }
        return implode("\n", $zeilen);
    }
}
