<?php

declare(strict_types=1);

// Das Zeitraum-Enum von verlauf_lesen steht in der reinen Rechenklasse.
require_once __DIR__ . '/VoiceVerlaufCalc.php';
require_once __DIR__ . '/VoiceGeraetProfilCalc.php';

/**
 * Sprachdialog — Werkzeugschicht.
 *
 * Das Modell ruft Werkzeuge aus diesem Katalog; ausgeführt wird ausschließlich
 * hier, gegen die vorhandenen Modulwege. Drei Regeln, die alle Werkzeuge
 * einhalten:
 *   1. Der Katalog ist die Weißliste — kein Aktionsname aus dem Modell wird
 *      je durchgereicht, jede Nutzlast wird feldweise gebaut.
 *   2. Antworten sind sprachgerecht schmal (VoiceCap): niemals ganze Zustände,
 *      der volle Einkaufszustand hat 166.000 Zeichen.
 *   3. Jede Antwort trägt `sag` — der Server formuliert den Satz, das Modell
 *      liest vor. Ein Modell, das aus rohen Fehlercodes selbst Sätze baut,
 *      erfindet Erklärungen.
 *
 * Stand: Etappe 1 — die lesenden Werkzeuge. Schreiben, Auflösen und Löschen
 * folgen in den nächsten Etappen.
 */
trait VoiceTools
{
    /* Routinen sind ein eigenes Modul; das Sprachwerkzeug spricht sie ueber die
       Instanzliste an, nicht ueber eine Property -- es koennen mehrere sein
       (eine je Kind), und alle sind gleichberechtigt. */
    private const VOICE_ROUTINES_GUID = '{B1DF065E-80F5-49DF-B2B8-3CE657ED23BB}';
    private const VOICE_CHORES_GUID   = '{EE6DEDE0-C67E-42A7-A797-3B155611B8DB}';

    /** Obergrenze je Werkzeugantwort in Zeichen (json_encode-Länge). */
    private static int $VOICE_CAP = 2000;

    /**
     * Der Katalog. `schema` ist das OpenAI-Function-Schema; `art` steuert
     * Protokoll und (später) die Bestätigungspflicht.
     */
    private function VoiceKatalog(): array
    {
        return [
            'tag_uebersicht' => [
                'art' => 'lesen',
                'beschreibung' => 'Übersicht eines Tages: Termine, fällige und überfällige Aufgaben, Geburtstage, Schulzeiten, Abendessen und die Zahl der Einkäufe. Für Fragen wie "Was steht heute/morgen an?".',
                'schema' => [
                    'type' => 'object', 'additionalProperties' => false,
                    'properties' => [
                        'tag' => ['type' => 'string', 'description' => '"heute", "morgen" oder ein Datum JJJJ-MM-TT'],
                    ],
                    'required' => ['tag'],
                ],
            ],
            'einkaufsliste_lesen' => [
                'art' => 'lesen',
                'beschreibung' => 'Liest die Einkaufsliste: was noch zu kaufen ist und was schon im Wagen liegt. '
                    . 'Für die Frage nach EINEM Artikel („steht Butter drauf?") den Namen in suche angeben — '
                    . 'die Antwort ist dann vollständig, auch bei einer langen Liste.',
                'schema' => [
                    'type' => 'object', 'additionalProperties' => false,
                    'properties' => [
                        'liste' => ['type' => ['string', 'null'], 'description' => 'Name der Einkaufsliste; null = Standardliste'],
                        /* Ohne diese Suche war die Frage „steht X drauf?" nicht zu
                           beantworten: die Liste kam auf 25 Artikel gekuerzt, und
                           bei 150 Artikeln sagte das Modell zu Recht, es koenne
                           nichts Sicheres sagen. */
                        'suche' => ['type' => ['string', 'null'],
                                    'description' => 'Nach diesem Artikel suchen (Teilwort genügt); null = ganze Liste'],
                    ],
                    'required' => ['liste', 'suche'],
                ],
            ],
            'aufgaben_lesen' => [
                'art' => 'lesen',
                'beschreibung' => 'Liest die Aufgabenliste: offene, heutige oder überfällige Aufgaben.',
                'schema' => [
                    'type' => 'object', 'additionalProperties' => false,
                    'properties' => [
                        'filter' => ['type' => 'string', 'enum' => ['offen', 'heute', 'ueberfaellig', 'alle']],
                        'liste'  => ['type' => ['string', 'null'], 'description' => 'Name der Aufgabenliste; null = Standardliste'],
                    ],
                    'required' => ['filter', 'liste'],
                ],
            ],
            'stundenplan_lesen' => [
                'art' => 'lesen',
                'beschreibung' => 'Der Stundenplan der Kinder an EINEM Tag: welche Fächer anstehen, '
                    . 'mit Uhrzeit, Raum und Lehrer, samt Entfall und Vertretung — dazu Schulschluss '
                    . 'und Betreuung. Für Fragen wie „Was hat Tim am Dienstag für Unterricht?", '
                    . '„Wann hat Mia morgen Schluss?" oder „Fällt bei Tim etwas aus?".',
                'schema' => [
                    'type' => 'object', 'additionalProperties' => false,
                    'properties' => [
                        'kind' => ['type' => ['string', 'null'],
                                   'description' => 'Name des Kindes; null = alle Kinder'],
                        'tag'  => ['type' => 'string',
                                   'description' => '"heute", "morgen", ein Wochentag wie "Dienstag" oder ein Datum JJJJ-MM-TT'],
                    ],
                    'required' => ['kind', 'tag'],
                ],
            ],
            'aemtchen_lesen' => [
                'art' => 'lesen',
                'beschreibung' => 'Der Ämtchenplan der Familie: wer an einem Tag oder in dieser Woche '
                    . 'für welches Ämtchen zuständig ist und ob es schon erledigt ist. Für Fragen wie '
                    . '„Wer bringt heute den Müll raus?", „Was muss Tim heute machen?", '
                    . '„Wer räumt morgen den Tisch ab?" oder „Was steht diese Woche an?".',
                'schema' => [
                    'type' => 'object', 'additionalProperties' => false,
                    'properties' => [
                        'person' => ['type' => ['string', 'null'],
                                     'description' => 'Name des Familienmitglieds; null = alle'],
                        'tag'    => ['type' => 'string',
                                     'description' => '"heute", "morgen", ein Wochentag wie "Dienstag", '
                                         . 'ein Datum JJJJ-MM-TT oder "Woche" für die ganze Woche'],
                    ],
                    'required' => ['person', 'tag'],
                ],
            ],
            'hausaufgaben_lesen' => [
                'art' => 'lesen',
                'beschreibung' => 'Die Hausaufgaben der Kinder: welches Fach, bis wann, mit Notiz. '
                    . 'Für Fragen wie „Was hat Tim für morgen auf?", „Hat Mia noch Hausaufgaben?" '
                    . 'oder „Was ist überfällig?".',
                'schema' => [
                    'type' => 'object', 'additionalProperties' => false,
                    'properties' => [
                        'kind' => ['type' => ['string', 'null'],
                                   'description' => 'Name des Kindes; null = alle Kinder'],
                        'tag'  => ['type' => 'string',
                                   'description' => '"heute", "morgen", ein Wochentag, ein Datum JJJJ-MM-TT oder "alle" für offene ohne Einschränkung'],
                    ],
                    'required' => ['kind', 'tag'],
                ],
            ],
            'hausaufgabe_anlegen' => [
                'art' => 'schreiben',
                'beschreibung' => 'Eine Hausaufgabe eintragen: Kind, Fach, bis wann, dazu was zu tun ist. '
                    . 'Für Sätze wie „Tim hat in Mathe Seite 42 bis Donnerstag auf".',
                'schema' => [
                    'type' => 'object', 'additionalProperties' => false,
                    'properties' => [
                        'kind'  => ['type' => 'string', 'description' => 'Name des Kindes'],
                        'fach'  => ['type' => 'string', 'description' => 'Schulfach, wie gesagt („Mathe" reicht)'],
                        'tag'   => ['type' => 'string',
                                    'description' => 'Bis wann sie fertig sein muss: "heute", "morgen", ein Wochentag oder JJJJ-MM-TT'],
                        'notiz' => ['type' => ['string', 'null'], 'description' => 'Was zu tun ist, z. B. „S. 42 Nr. 3-5"'],
                    ],
                    'required' => ['kind', 'fach', 'tag', 'notiz'],
                ],
            ],
            'hausaufgabe_abhaken' => [
                'art' => 'schreiben',
                'beschreibung' => 'Eine Hausaufgabe als erledigt markieren (oder das zurücknehmen). '
                    . 'Passen mehrere, kommen sie als Kandidaten zurück — dann nach dem Fach fragen.',
                'schema' => [
                    'type' => 'object', 'additionalProperties' => false,
                    'properties' => [
                        'kind'     => ['type' => 'string', 'description' => 'Name des Kindes'],
                        'fach'     => ['type' => ['string', 'null'], 'description' => 'Schulfach; null = alle offenen des Kindes'],
                        'tag'      => ['type' => ['string', 'null'], 'description' => 'Fälligkeit zur Einschränkung; null = ohne'],
                        'erledigt' => ['type' => 'boolean', 'description' => 'true = abhaken, false = zurücknehmen'],
                    ],
                    'required' => ['kind', 'fach', 'tag', 'erledigt'],
                ],
            ],
            'rezepte_lesen' => [
                'art' => 'lesen',
                'beschreibung' => 'Die gespeicherten Rezepte (Rezept-Favoritenlisten): ohne Angabe alle Namen, mit einem Rezeptnamen dessen Zutaten.',
                'schema' => [
                    'type' => 'object', 'additionalProperties' => false,
                    'properties' => [
                        'rezept' => ['type' => ['string', 'null'], 'description' => 'Name eines Rezepts für die Zutaten; null = alle Rezepte auflisten'],
                        'liste'  => ['type' => ['string', 'null'], 'description' => 'Einkaufsliste, zu der die Rezepte gehören; null = Standardliste'],
                    ],
                    'required' => ['rezept', 'liste'],
                ],
            ],
            'rezept_einkaufen' => [
                'art' => 'schreiben',
                'beschreibung' => 'Setzt die Zutaten eines Rezepts auf die Einkaufsliste.',
                'schema' => [
                    'type' => 'object', 'additionalProperties' => false,
                    'properties' => [
                        'rezept' => ['type' => 'string', 'description' => 'Name des Rezepts'],
                        'liste'  => ['type' => ['string', 'null'], 'description' => 'Ziel-Einkaufsliste; null = Standardliste'],
                    ],
                    'required' => ['rezept', 'liste'],
                ],
            ],
            'einkauf_hinzufuegen' => [
                'art' => 'schreiben',
                'beschreibung' => 'Setzt einen oder mehrere Artikel auf die Einkaufsliste.',
                'schema' => [
                    'type' => 'object', 'additionalProperties' => false,
                    'properties' => [
                        'artikel' => [
                            'type' => 'array', 'description' => 'Die Artikel', 'maxItems' => 20,
                            'items' => [
                                'type' => 'object', 'additionalProperties' => false,
                                'properties' => [
                                    'name'  => ['type' => 'string', 'description' => 'Nur der reine Artikel, z.B. "Cola", "Milch"'],
                                    'menge' => ['type' => ['string', 'null'], 'description' => 'Nur die Menge, z.B. "2", "500 g", null'],
                                    'info'  => ['type' => ['string', 'null'], 'description' => 'Zusatzinfo/Gebinde, z.B. "Dosen im Karton", "TK", "die große Flasche"; sonst null'],
                                ],
                                'required' => ['name', 'menge', 'info'],
                            ],
                        ],
                        'liste' => ['type' => ['string', 'null'], 'description' => 'Ziel-Einkaufsliste; null = Standardliste'],
                    ],
                    'required' => ['artikel', 'liste'],
                ],
            ],
            'aufgabe_anlegen' => [
                'art' => 'schreiben',
                'beschreibung' => 'Legt eine neue Aufgabe an.',
                'schema' => [
                    'type' => 'object', 'additionalProperties' => false,
                    'properties' => [
                        'titel'   => ['type' => 'string'],
                        'info'    => ['type' => ['string', 'null']],
                        'frist'   => ['type' => ['string', 'null'], 'description' => 'Fälligkeitsdatum JJJJ-MM-TT oder null'],
                        'uhrzeit' => ['type' => ['string', 'null'], 'description' => 'HH:MM oder null (dann ganztägig)'],
                        'wichtig' => ['type' => 'boolean'],
                        'liste'   => ['type' => ['string', 'null'], 'description' => 'Ziel-Aufgabenliste; null = Standardliste'],
                    ],
                    'required' => ['titel', 'info', 'frist', 'uhrzeit', 'wichtig', 'liste'],
                ],
            ],
            'abhaken' => [
                'art' => 'schreiben',
                'beschreibung' => 'Hakt eine Aufgabe ab, legt einen Einkaufsartikel in den Wagen oder setzt einen Schritt in einer Routine auf erledigt (jeweils auch rückgängig).',
                'schema' => [
                    'type' => 'object', 'additionalProperties' => false,
                    'properties' => [
                        'was'      => ['type' => 'string', 'description' => 'Titel der Aufgabe oder Name des Artikels'],
                        'bereich'  => ['type' => ['string', 'null'], 'enum' => ['aufgabe', 'einkauf', 'routine', null],
                                       'description' => 'Wo suchen; null = zuerst Aufgaben, dann Einkauf, dann Routinen'],
                        'erledigt' => ['type' => 'boolean', 'description' => 'true = abhaken/in den Wagen, false = zurück'],
                        'liste'    => ['type' => ['string', 'null']],
                    ],
                    'required' => ['was', 'bereich', 'erledigt', 'liste'],
                ],
            ],
            'termine_lesen' => [
                'art' => 'lesen',
                'beschreibung' => 'Liest anstehende Termine aus dem Kalender. Jede Zeile nennt '
                    . 'Zeit, Titel, Ort und die Personen, für die der Termin eingetragen ist.',
                'schema' => [
                    'type' => 'object', 'additionalProperties' => false,
                    'properties' => [
                        'von'  => ['type' => 'string', 'description' => '"heute", "morgen" oder ein Datum JJJJ-MM-TT'],
                        'tage' => ['type' => 'integer', 'description' => 'Anzahl Tage ab "von", 1 bis 31'],
                        /* Fragt jemand nach EINEM Termin („für wen ist Powerfit?"),
                           soll das Modell nicht einen Zeitraum vorlesen müssen. */
                        'titel' => ['type' => ['string', 'null'], 'description' =>
                            'Optional: nur Termine, deren Titel diesen Text enthält. '
                            . 'Bei einer Frage nach einem einzelnen Termin damit suchen und '
                            . '"tage" gross wählen (z. B. 31).'],
                    ],
                    'required' => ['von', 'tage'],
                ],
            ],
            'termin_anlegen' => [
                'art' => 'schreiben',
                'beschreibung' => 'Legt einen neuen Termin im Kalender an.',
                'schema' => [
                    'type' => 'object', 'additionalProperties' => false,
                    'properties' => [
                        'titel'    => ['type' => 'string'],
                        'datum'    => ['type' => 'string', 'description' => 'JJJJ-MM-TT (bei Wiederholung der erste Termin)'],
                        'von'      => ['type' => ['string', 'null'], 'description' => 'Beginn HH:MM oder null (dann ganztägig)'],
                        'bis'      => ['type' => ['string', 'null'], 'description' => 'Ende HH:MM oder null'],
                        'ort'      => ['type' => ['string', 'null']],
                        'kalender' => ['type' => ['string', 'null'], 'description' => 'Name des Kalenders; null = Standardkalender'],
                        'wiederholung'     => ['type' => ['string', 'null'], 'enum' => ['woechentlich', 'zweiwoechentlich', 'monatlich', null], 'description' => 'Wiederholung oder null (einmalig). Bei wöchentlich bestimmt der Wochentag von "datum" den Takt — für "jeden Dienstag" datum auf einen Dienstag legen.'],
                        'wiederhol_anzahl' => ['type' => ['integer', 'null'], 'description' => 'Anzahl der Termine inkl. des ersten (z.B. 15) oder null'],
                        'wiederhol_bis'    => ['type' => ['string', 'null'], 'description' => 'Enddatum der Wiederholung JJJJ-MM-TT oder null (statt Anzahl)'],
                    ],
                    'required' => ['titel', 'datum', 'von', 'bis', 'ort', 'kalender', 'wiederholung', 'wiederhol_anzahl', 'wiederhol_bis'],
                ],
            ],
            'termin_aendern' => [
                'art' => 'schreiben',
                'beschreibung' => 'Ändert einen bestehenden Termin: verschiebt ihn auf ein anderes Datum oder eine andere Uhrzeit, oder ändert Titel bzw. Ort. Der Termin wird über seinen Namen gefunden. Nur Felder setzen, die sich ändern; der Rest bleibt.',
                'schema' => [
                    'type' => 'object', 'additionalProperties' => false,
                    'properties' => [
                        'welcher'     => ['type' => 'string', 'description' => 'Name/Titel des zu ändernden Termins'],
                        'suchtag'     => ['type' => ['string', 'null'], 'description' => 'Grober Zeitpunkt zum Eingrenzen: "heute", "morgen" oder JJJJ-MM-TT; null = kommende 31 Tage'],
                        'neues_datum' => ['type' => ['string', 'null'], 'description' => 'Neues Datum JJJJ-MM-TT oder null (Datum bleibt)'],
                        'neue_von'    => ['type' => ['string', 'null'], 'description' => 'Neue Startzeit HH:MM oder null (Zeit bleibt)'],
                        'neue_bis'    => ['type' => ['string', 'null'], 'description' => 'Neue Endzeit HH:MM oder null'],
                        'neuer_titel' => ['type' => ['string', 'null'], 'description' => 'Neuer Titel oder null (bleibt)'],
                        'neuer_ort'   => ['type' => ['string', 'null'], 'description' => 'Neuer Ort; null = bleibt, "" = Ort entfernen'],
                        'umfang'      => ['type' => ['string', 'null'], 'enum' => ['einzeln', 'serie', null], 'description' => 'Nur bei Serienterminen: "einzeln" = dieses Vorkommen, "serie" = ganze Serie. Sonst null — bei einer Serie fragt das Werkzeug von selbst nach.'],
                    ],
                    'required' => ['welcher', 'suchtag', 'neues_datum', 'neue_von', 'neue_bis', 'neuer_titel', 'neuer_ort', 'umfang'],
                ],
            ],
            'loeschen' => [
                'art' => 'gefaehrlich',
                'beschreibung' => 'Löscht endgültig eine Aufgabe, einen Einkaufsartikel, einen Termin oder eine Notiz. IMMER zweistufig: Der erste Aufruf (marke = null) löscht NICHTS, sondern liefert eine Rückfrage und eine "marke". Sprich die Rückfrage, warte auf ein klares Ja und rufe dann GENAU DIESES Werkzeug erneut mit derselben marke auf. Bei Nein rufe nicht erneut auf.',
                'schema' => [
                    'type' => 'object', 'additionalProperties' => false,
                    'properties' => [
                        'was'     => ['type' => 'string', 'description' => 'Titel der Aufgabe, Name des Artikels, Titel des Termins oder der Notiz'],
                        'bereich' => ['type' => 'string', 'enum' => ['aufgabe', 'einkauf', 'termin', 'notiz'], 'description' => 'Was gelöscht werden soll'],
                        'liste'   => ['type' => ['string', 'null'], 'description' => 'Liste bei Aufgabe/Einkauf, Ordner beziehungsweise Person bei Notiz; null = Standard'],
                        'umfang'  => ['type' => ['string', 'null'], 'enum' => ['einzeln', 'serie', null], 'description' => 'Nur bei Serienterminen: "einzeln" = dieses Vorkommen, "serie" = ganze Serie. Sonst null — bei einer Serie fragt das Werkzeug von selbst nach.'],
                        'marke'   => ['type' => ['string', 'null'], 'description' => 'null beim ersten Aufruf; beim zweiten die marke aus der ersten Antwort'],
                    ],
                    'required' => ['was', 'bereich', 'liste', 'umfang', 'marke'],
                ],
            ],
            'essensplan_lesen' => [
                'art' => 'lesen',
                'beschreibung' => 'Liest den Essensplan: was an einem Tag oder in den nächsten Tagen gekocht wird.',
                'schema' => [
                    'type' => 'object', 'additionalProperties' => false,
                    'properties' => [
                        'von'  => ['type' => 'string', 'description' => '"heute", "morgen", ein Wochentag oder JJJJ-MM-TT'],
                        'tage' => ['type' => 'integer', 'description' => 'Anzahl Tage ab "von", 1 bis 14'],
                    ],
                    'required' => ['von', 'tage'],
                ],
            ],
            'essen_planen' => [
                'art' => 'schreiben',
                'beschreibung' => 'Legt fest, was an einem Tag gekocht wird — oder streicht den Eintrag. Ein gespeichertes Rezept wird als Rezept eingetragen (dann hängen die Zutaten daran), alles andere als freier Text wie "Reste" oder "Essen gehen".',
                'schema' => [
                    'type' => 'object', 'additionalProperties' => false,
                    'properties' => [
                        'tag'     => ['type' => 'string', 'description' => '"heute", "morgen", ein Wochentag oder JJJJ-MM-TT'],
                        'gericht' => ['type' => ['string', 'null'], 'description' => 'Name des Gerichts; null oder "" streicht den Tag'],
                    ],
                    'required' => ['tag', 'gericht'],
                ],
            ],
            'symcon_handbuch' => [
                'art' => 'lesen',
                'beschreibung' => 'Schlägt eine Frage zu Symcon im offiziellen Handbuch nach — Benutzerteil (Einführung, Grundlagen, Komponenten, Vorgehensweisen) und Entwicklerbereich samt Befehlsreferenz aller PHP-Funktionen. Nutze das IMMER, wenn jemand etwas über Symcon selbst wissen will, statt aus dem Gedächtnis zu antworten.',
                'schema' => [
                    'type' => 'object', 'additionalProperties' => false,
                    'properties' => [
                        'frage' => ['type' => 'string', 'description' => 'Das Stichwort oder die Frage, z.B. "SetValue", "Ereignis anlegen", "Variablenprofil"'],
                    ],
                    'required' => ['frage'],
                ],
            ],
            'notizen_lesen' => [
                'art' => 'lesen',
                'beschreibung' => 'Liest Notizen — optional nur aus dem Ordner einer Person oder gefiltert nach einem Stichwort.',
                'schema' => [
                    'type' => 'object', 'additionalProperties' => false,
                    'properties' => [
                        'person' => ['type' => ['string', 'null'], 'description' => 'Name der Person bzw. des Ordners; null = alle Notizen'],
                        'suche'  => ['type' => ['string', 'null'], 'description' => 'Stichwort in Titel oder Text; null = keine Einschränkung'],
                    ],
                    'required' => ['person', 'suche'],
                ],
            ],
            'notiz_anlegen' => [
                'art' => 'schreiben',
                'beschreibung' => 'Legt eine Notiz an. Denk dir aus dem Gesagten einen kurzen, treffenden Titel aus. Ohne Person landet die Notiz im Ordner des Kachel-Benutzers.',
                'schema' => [
                    'type' => 'object', 'additionalProperties' => false,
                    'properties' => [
                        'titel'  => ['type' => 'string', 'description' => 'Kurzer, selbst ausgedachter Titel'],
                        'text'   => ['type' => 'string', 'description' => 'Der Notiztext'],
                        'person' => ['type' => ['string', 'null'], 'description' => 'Name der Person, in deren Ordner die Notiz soll; null = Kachel-Benutzer'],
                    ],
                    'required' => ['titel', 'text', 'person'],
                ],
            ],
            'notiz_aendern' => [
                'art' => 'schreiben',
                'beschreibung' => 'Ändert eine Notiz: neuer Titel, neuer Text, oder verschiebt sie in den Ordner einer anderen Person.',
                'schema' => [
                    'type' => 'object', 'additionalProperties' => false,
                    'properties' => [
                        'welche'      => ['type' => 'string', 'description' => 'Titel oder Stichwort der Notiz'],
                        'person'      => ['type' => ['string', 'null'], 'description' => 'Ordner zum Eingrenzen der Suche; null = überall'],
                        'neuer_titel' => ['type' => ['string', 'null'], 'description' => 'Neuer Titel oder null'],
                        'neuer_text'  => ['type' => ['string', 'null'], 'description' => 'Neuer Text (ersetzt den alten) oder null'],
                        'neue_person' => ['type' => ['string', 'null'], 'description' => 'In den Ordner dieser Person verschieben; null = bleibt'],
                    ],
                    'required' => ['welche', 'person', 'neuer_titel', 'neuer_text', 'neue_person'],
                ],
            ],
            'nachricht_senden' => [
                'art' => 'schreiben',
                'beschreibung' => 'Schickt eine kurze Mitteilung als Push auf die Geräte des Haushalts oder einer einzelnen Person. Für Ausrichten und Erinnern („sag <Name>, er soll etwas erledigen"). NICHT für Antworten an den Sprechenden selbst — die sagst du einfach.',
                'schema' => [
                    'type' => 'object', 'additionalProperties' => false,
                    'properties' => [
                        'text'   => ['type' => 'string', 'description' => 'Der Text der Mitteilung, höchstens 200 Zeichen'],
                        'an'     => ['type' => ['string', 'null'], 'description' => 'Name der Person; null = alle Geräte des Haushalts'],
                        'titel'  => ['type' => ['string', 'null'], 'description' => 'Kurze Überschrift oder null'],
                    ],
                    'required' => ['text', 'an', 'titel'],
                ],
            ],
            /* Geräte im Haus (Trait VoiceDevices). `tor` ist der Riegel: die
               Werkzeuge stehen IMMER im Katalog, damit eine Sitzung, die vor dem
               Abschalten geprägt wurde, „ausgeschaltet" hört statt „kann ich
               nicht" — sichtbar für das Modell sind sie nur bei offenem Riegel
               (VoiceToolSpec). `steuern` ist schreibend, aber ohne Inhaltssperre
               (siehe VoiceRunTool). */
            'geraete_lesen' => [
                'art' => 'lesen', 'tor' => 'geraete',
                'beschreibung' => 'Liest den Zustand von Geräten im Haus: eine Lampe, ein Thermostat, ein Rollladen — oder alle Geräte eines Raums („Was ist im Wohnzimmer an?", „Welche Geräte gibt es im Bad?"). Nur lesen, nichts ändern.',
                'schema' => [
                    'type' => 'object', 'additionalProperties' => false,
                    'properties' => [
                        'geraet' => ['type' => ['string', 'null'], 'description' => 'Name des Geräts wie gesprochen, z.B. "Deckenlampe", "Thermostat"; null = alle Geräte des Raums'],
                        'raum'   => ['type' => ['string', 'null'], 'description' => 'Raumname, z.B. "Wohnzimmer"; null = überall'],
                        'filter' => ['type' => 'string', 'enum' => ['alle', 'an', 'aus'], 'description' => '"an" = nur eingeschaltete, "aus" = nur ausgeschaltete, sonst "alle"'],
                        'id'     => ['type' => ['integer', 'null'], 'description' => 'Kennung aus einer Kandidatenliste; sonst null'],
                    ],
                    'required' => ['geraet', 'raum', 'filter', 'id'],
                ],
            ],
            /* Verlaufsfragen (29.09.2026): vergangene Werte aus dem Symcon-Archiv
               fuer Geraete aus demselben Katalog — nur lesen (VoiceVerlauf). */
            'verlauf_lesen' => [
                'art' => 'lesen', 'tor' => 'geraete',
                'beschreibung' => 'Liest VERGANGENE Werte eines Geräts oder Sensors aus dem Archiv: Temperatur, Luftfeuchte, Verbrauch, Laufzeit („Wie warm war es gestern Nacht im Kinderzimmer?", „Wie viel Strom haben wir diese Woche verbraucht?", „Wie lange war die Heizung gestern an?"). Den gesprochenen Zeitraum in "zeitraum" übersetzen; einen bestimmten vergangenen Tag („letzten Dienstag", „am 20. September") als "tag" mit "datum". Für den aktuellen Wert geraete_lesen nehmen.',
                'schema' => [
                    'type' => 'object', 'additionalProperties' => false,
                    'properties' => [
                        'geraet'   => ['type' => ['string', 'null'], 'description' => 'Gerät oder Messwert wie gesprochen, z.B. "Temperatur", "Stromzähler", "Heizung"'],
                        'raum'     => ['type' => ['string', 'null'], 'description' => 'Raumname, z.B. "Kinderzimmer"; null = überall'],
                        'id'       => ['type' => ['integer', 'null'], 'description' => 'Kennung aus einer Kandidatenliste; sonst null'],
                        'zeitraum' => ['type' => 'string', 'enum' => VoiceVerlaufCalc::ARTEN,
                                       'description' => 'letzte_nacht = gestern 22 Uhr bis heute 6 Uhr; tag = ein bestimmter Tag in "datum"'],
                        'datum'    => ['type' => ['string', 'null'], 'description' => 'Nur bei zeitraum "tag": JJJJ-MM-TT; sonst null'],
                    ],
                    'required' => ['geraet', 'raum', 'id', 'zeitraum', 'datum'],
                ],
            ],
            'geraete_suchen' => [
                'art' => 'lesen', 'tor' => 'geraete',
                'beschreibung' => 'Sucht freigegebene Geräte lose — wenn der Nutzer ein Gerät umschreibt („die Lampe über dem Esstisch"), eine Etage nennt („oben im Bad") oder geraet_steuern nichts Eindeutiges fand. Liefert Kandidaten mit Pfad (Etage › Raum › Gerät), Typ, möglichen Werten und "id"; mit der id rufst du dann geraet_steuern, geraete_lesen oder zeitplan_anlegen auf.',
                'schema' => [
                    'type' => 'object', 'additionalProperties' => false,
                    'properties' => [
                        'suche' => ['type' => ['string', 'null'], 'description' => 'Gesprochene Bezeichnung, auch umschrieben; null = alle im Raum'],
                        'raum'  => ['type' => ['string', 'null'], 'description' => 'Raum oder Etage, oder null'],
                    ],
                    'required' => ['suche', 'raum'],
                ],
            ],
            'geraet_steuern' => [
                'art' => 'steuern', 'tor' => 'geraete',
                'beschreibung' => 'Schaltet oder stellt EIN Gerät im Haus: Licht oder Steckdose an/aus, Helligkeit oder Temperatur auf einen Wert, Rollladen hoch/runter/auf Prozent, eine Betriebsart wählen. "wert" ist das gesprochene Ziel, z.B. "an", "aus", "umschalten", "50 Prozent", "21,5 Grad", "hoch", "runter", "Auto" — das Werkzeug prüft selbst, was das Gerät kann. Manche Geräte verlangen eine Rückfrage: dann kommt eine Frage und eine "marke" zurück, und es ist NICHTS geschaltet.',
                'schema' => [
                    'type' => 'object', 'additionalProperties' => false,
                    'properties' => [
                        'geraet' => ['type' => 'string', 'description' => 'Name des Geräts wie gesprochen'],
                        'raum'   => ['type' => ['string', 'null'], 'description' => 'Raumname zum Eingrenzen oder null'],
                        'wert'   => ['type' => 'string', 'description' => 'Zielzustand oder -wert in Worten oder als Zahl'],
                        'id'     => ['type' => ['integer', 'null'], 'description' => 'Kennung aus einer Kandidatenliste (geraete_suchen oder vorherige Antwort); sonst null'],
                        'marke'  => ['type' => ['string', 'null'], 'description' => 'null beim ersten Aufruf; beim zweiten die marke aus der Rückfrage'],
                    ],
                    'required' => ['geraet', 'raum', 'wert', 'id', 'marke'],
                ],
            ],
            'szene_starten' => [
                'art' => 'steuern', 'tor' => 'geraete',
                'beschreibung' => 'Startet eine Szene der Szenensteuerung („Szene Abend", „Kino") oder ein Skript („starte Gute Nacht"). Manche verlangen eine Rückfrage — dann kommt eine Frage und eine "marke" zurück, und es ist NICHTS gestartet.',
                'schema' => [
                    'type' => 'object', 'additionalProperties' => false,
                    'properties' => [
                        'name'  => ['type' => 'string', 'description' => 'Name der Szene oder des Skripts'],
                        'raum'  => ['type' => ['string', 'null'], 'description' => 'Raumname zum Eingrenzen oder null'],
                        'id'    => ['type' => ['integer', 'null'], 'description' => 'Kennung aus einer Kandidatenliste; sonst null'],
                        'marke' => ['type' => ['string', 'null'], 'description' => 'null beim ersten Aufruf; beim zweiten die marke aus der Rückfrage'],
                    ],
                    'required' => ['name', 'raum', 'id', 'marke'],
                ],
            ],
            'zeitplan_anlegen' => [
                'art' => 'schreiben', 'tor' => 'geraete',
                'beschreibung' => 'Plant eine Schaltung für SPÄTER — einmalig („in 55 Minuten", „um 22 Uhr", „morgen um 7") oder dauerhaft („jeden Tag um 11 Uhr", „werktags um 6:30", „samstags und sonntags um 9"). Gerät und "wert" wie bei geraet_steuern; für eine Szene oder ein Skript ist "wert" null. Es wird JETZT nichts geschaltet. Manche Geräte verlangen eine Rückfrage: dann kommt eine Frage und eine "marke" zurück, und es ist noch nichts geplant.',
                'schema' => [
                    'type' => 'object', 'additionalProperties' => false,
                    'properties' => [
                        'geraet'       => ['type' => 'string', 'description' => 'Name des Geräts, der Szene oder des Skripts wie gesprochen'],
                        'raum'         => ['type' => ['string', 'null'], 'description' => 'Raumname zum Eingrenzen oder null'],
                        'wert'         => ['type' => ['string', 'null'], 'description' => 'Zielzustand wie bei geraet_steuern ("an", "aus", "50 Prozent", "21 Grad"); null bei Szene oder Skript'],
                        'nach_minuten' => ['type' => ['integer', 'null'], 'description' => '„in 55 Minuten" → 55, „in zwei Stunden" → 120; sonst null'],
                        'uhrzeit'      => ['type' => ['string', 'null'], 'description' => 'Uhrzeit als HH:MM („um 11" → "11:00", „halb sieben" → "06:30"); null, wenn nach_minuten gesetzt ist'],
                        'datum'        => ['type' => ['string', 'null'], 'description' => 'Nur einmalig mit genanntem Datum: YYYY-MM-DD; sonst null (heute, wenn die Zeit noch kommt, sonst morgen)'],
                        'wiederholung' => ['type' => 'string', 'enum' => ['keine', 'taeglich', 'werktags', 'wochenende', 'woechentlich'], 'description' => '"keine" = einmalig; „jeden Tag" → taeglich; einzelne Tage → woechentlich mit wochentage'],
                        'wochentage'   => ['type' => ['array', 'null'], 'items' => ['type' => 'string', 'enum' => ['Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So']], 'description' => 'nur bei woechentlich, sonst null'],
                        'id'           => ['type' => ['integer', 'null'], 'description' => 'Kennung aus einer Kandidatenliste; sonst null'],
                        'marke'        => ['type' => ['string', 'null'], 'description' => 'null beim ersten Aufruf; beim zweiten die marke aus der Rückfrage'],
                    ],
                    'required' => ['geraet', 'raum', 'wert', 'nach_minuten', 'uhrzeit', 'datum', 'wiederholung', 'wochentage', 'id', 'marke'],
                ],
            ],
            'zeitplaene_lesen' => [
                'art' => 'lesen', 'tor' => 'geraete',
                'beschreibung' => 'Liest die geplanten Schaltungen (Timer und Zeitpläne) — alle, die eines Geräts oder die eines Raums.',
                'schema' => [
                    'type' => 'object', 'additionalProperties' => false,
                    'properties' => [
                        'geraet' => ['type' => ['string', 'null'], 'description' => 'Gerätename oder null = alle'],
                        'raum'   => ['type' => ['string', 'null'], 'description' => 'Raumname oder null'],
                        'nur'    => ['type' => 'string', 'enum' => ['alle', 'einmal', 'dauerhaft'], 'description' => '"einmal" = nur Timer, "dauerhaft" = nur Wiederholungen'],
                    ],
                    'required' => ['geraet', 'raum', 'nur'],
                ],
            ],
            'zeitplan_loeschen' => [
                'art' => 'schreiben', 'tor' => 'geraete',
                'beschreibung' => 'Löscht geplante Schaltungen: die eines Geräts, oder eine bestimmte über die "id" aus zeitplaene_lesen. Bei mehreren Treffern kommt die Liste als Rückfrage zurück — dann mit "id" oder mit umfang "alle" erneut aufrufen.',
                'schema' => [
                    'type' => 'object', 'additionalProperties' => false,
                    'properties' => [
                        'geraet' => ['type' => ['string', 'null'], 'description' => 'Gerätename oder null, wenn id gesetzt ist'],
                        'raum'   => ['type' => ['string', 'null'], 'description' => 'Raumname oder null'],
                        'id'     => ['type' => ['integer', 'null'], 'description' => 'id eines Zeitplans aus zeitplaene_lesen oder der Rückfrage; sonst null'],
                        'nur'    => ['type' => 'string', 'enum' => ['alle', 'einmal', 'dauerhaft'], 'description' => 'Eingrenzung wie bei zeitplaene_lesen'],
                        'umfang' => ['type' => 'string', 'enum' => ['einer', 'alle'], 'description' => '"alle" = alle Treffer löschen, sonst "einer"'],
                    ],
                    'required' => ['geraet', 'raum', 'id', 'nur', 'umfang'],
                ],
            ],
        ];
    }

    /**
     * Das `tools`-Feld der Realtime-Sitzung, direkt aus dem Katalog. Mit Home
     * Agent ersetzen dessen Werkzeuge die eigenen Gerätewerkzeuge; ein
     * Sprachgerät ohne Schalterlaubnis bekommt gar keine.
     */
    private function VoiceToolSpec(string $userId = '', bool $geraeteErlaubt = true): array
    {
        $spec = [];
        // Einmal je Prägung, nicht je Eintrag: der Riegel liest Konfiguration und Attribute.
        $geraete = $geraeteErlaubt && $this->VoiceGeraeteOk();
        $ha = $geraete && $this->VoiceHaAktiv();
        foreach ($this->VoiceKatalog() as $name => $def) {
            if (($def['tor'] ?? '') === 'geraete' && (!$geraete || $ha)) {
                continue;
            }
            $spec[] = [
                'type'        => 'function',
                'name'        => $name,
                'description' => (string)$def['beschreibung'],
                'parameters'  => $def['schema'],
            ];
        }
        if ($ha) {
            array_push($spec, ...$this->VoiceHaListe($this->VoiceHaToken($userId))['werkzeuge']);
        }
        return $spec;
    }

    /**
     * Ausführung: Weißliste, Argumente dekodieren, Werkzeugzweig, Deckel.
     * @param array{userId:string,defaults:array} $ctx
     * @return array<string,mixed>
     */
    private function VoiceRunTool(string $name, string $argsJson, array $ctx): array
    {
        $katalog = $this->VoiceKatalog();
        /* Mit Home Agent gelten dessen Werkzeuge statt der eigenen — beide
           Richtungen gesperrt, auch für Sitzungen, die vor dem Umschalten
           geprägt wurden. */
        $ha = $this->VoiceHaAktiv();
        if ($ha) {
            foreach (VoiceHomeAgentCalc::WERKZEUGE as $haName => $haArt) {
                $katalog[$haName] = ['art' => $haArt, 'tor' => 'homeagent'];
            }
        }
        $tor = (string)($katalog[$name]['tor'] ?? '');
        if (!isset($katalog[$name]) || ($ha && $tor === 'geraete')) {
            // Zeichen für Manipulation oder ein halluziniertes Werkzeug.
            $this->VoiceLogEintrag($name, 'unbekanntes Werkzeug', false);
            return $this->VoiceErr('unknown_tool', $this->Translate('I cannot do that.'));
        }
        /* Der Riegel der Gerätesteuerung JE AUFRUF — die einzige Stelle, die eine
           Sitzung aufhält, die geprägt wurde, bevor jemand den Schalter umlegte
           oder die Einwilligung widerrief. */
        if ($tor === 'geraete' || $tor === 'homeagent') {
            /* Sprachgeraet ohne Schalterlaubnis (Profil am Geraeteeintrag): auch
               dann zu, wenn das Modell das Werkzeug trotzdem aufruft. */
            if (($ctx['geraete'] ?? true) === false) {
                $this->VoiceLogEintrag($name, 'Gerätesteuerung für dieses Sprachgerät nicht erlaubt', false);
                return $this->VoiceErr('nicht_erlaubt', $this->Translate('This voice device may not control devices.'));
            }
            $zu = $this->VoiceGeraeteTorZu();
            if ($zu !== null) {
                $this->VoiceLogEintrag($name, 'Gerätesteuerung gesperrt: ' . (string)($zu['error']['code'] ?? '?'), false);
                return $zu;
            }
        }
        $args = json_decode($argsJson, true);
        if (!is_array($args)) {
            $args = [];
        }
        /* Doppelte Ausfuehrung abwehren — nur bei schreibenden Werkzeugen, denn
           zweimal lesen schadet nicht. Zwei Ebenen, weil sie verschiedene
           Faelle treffen (Begruendung in VoiceDoppelt).
           AUSNAHME Geräte (`steuern`): nur die erste Ebene (dieselbe call_id
           doppelt zugestellt). Die Inhaltssperre würde „Licht an – aus – an"
           binnen 90 s mit „habe ich gerade schon gemacht" beantworten und NICHT
           schalten — Schalten ist umkehrbar und darf sich wiederholen. */
        $art = (string)($katalog[$name]['art'] ?? 'lesen');
        $schreibt = in_array($art, ['schreiben', 'gefaehrlich', 'steuern'], true);
        $inhalt = $schreibt && $art !== 'steuern';
        $fnId = trim((string)($ctx['fnId'] ?? ''));
        $wiederholt = null;
        if ($schreibt) {
            $wiederholt = $this->VoiceDoppelt($name, $argsJson, $ctx, $fnId, $inhalt);
            if ($wiederholt !== null) {
                $this->VoiceLogEintrag($name, 'doppelter Aufruf abgewiesen', true);
                return $this->VoiceCap($wiederholt);
            }
        }
        try {
            $antwort = match ($name) {
                'tag_uebersicht'      => $this->VoiceToolTag($args),
                'einkaufsliste_lesen' => $this->VoiceToolEinkauf($args, $ctx),
                'aufgaben_lesen'      => $this->VoiceToolAufgaben($args, $ctx),
                'stundenplan_lesen'   => $this->VoiceToolStundenplan($args, $ctx),
                'aemtchen_lesen'      => $this->VoiceToolAemtchen($args, $ctx),
                'hausaufgaben_lesen'  => $this->VoiceToolHausaufgabenLesen($args, $ctx),
                'hausaufgabe_anlegen' => $this->VoiceToolHausaufgabeAnlegen($args, $ctx),
                'hausaufgabe_abhaken' => $this->VoiceToolHausaufgabeAbhaken($args, $ctx),
                'rezepte_lesen'       => $this->VoiceToolRezepte($args, $ctx),
                'rezept_einkaufen'    => $this->VoiceToolRezeptEinkaufen($args, $ctx),
                'einkauf_hinzufuegen' => $this->VoiceToolEinkaufHinzu($args, $ctx),
                'aufgabe_anlegen'     => $this->VoiceToolAufgabeAnlegen($args, $ctx),
                'abhaken'             => $this->VoiceToolAbhaken($args, $ctx),
                'termine_lesen'       => $this->VoiceToolTermineLesen($args, $ctx),
                'termin_anlegen'      => $this->VoiceToolTerminAnlegen($args, $ctx),
                'termin_aendern'      => $this->VoiceToolTerminAendern($args, $ctx),
                'loeschen'            => $this->VoiceToolLoeschen($args, $ctx),
                'essensplan_lesen'    => $this->VoiceToolEssensplanLesen($args, $ctx),
                'essen_planen'        => $this->VoiceToolEssenPlanen($args, $ctx),
                'symcon_handbuch'     => $this->VoiceToolHandbuch($args, $ctx),
                'notizen_lesen'       => $this->VoiceToolNotizenLesen($args, $ctx),
                'notiz_anlegen'       => $this->VoiceToolNotizAnlegen($args, $ctx),
                'notiz_aendern'       => $this->VoiceToolNotizAendern($args, $ctx),
                'nachricht_senden'    => $this->VoiceToolNachricht($args, $ctx),
                'geraete_lesen'       => $this->VoiceToolGeraeteLesen($args, $ctx),
                'verlauf_lesen'       => $this->VoiceToolVerlauf($args, $ctx),
                'geraete_suchen'      => $this->VoiceToolGeraeteSuchen($args, $ctx),
                'geraet_steuern'      => $this->VoiceToolGeraetSteuern($args, $ctx, 'geraet'),
                'szene_starten'       => $this->VoiceToolGeraetSteuern($args, $ctx, 'szene'),
                'zeitplan_anlegen'    => $this->VoiceToolZeitplanAnlegen($args, $ctx),
                'zeitplaene_lesen'    => $this->VoiceToolZeitplaeneLesen($args, $ctx),
                'zeitplan_loeschen'   => $this->VoiceToolZeitplanLoeschen($args, $ctx),
                'get_state', 'set_state', 'run_scene' => $this->VoiceHaAufruf($name, $args, $ctx),
            };
        } catch (\Throwable $e) {
            $this->SendDebug('Voice', 'Werkzeug ' . $name . ' warf: ' . $e->getMessage(), 0);
            $antwort = $this->VoiceErr('intern', $this->Translate('Something went wrong — nothing was changed.'));
        }
        if ($schreibt) {
            if (($antwort['ok'] ?? false) === true) {
                if ($inhalt) {
                    $this->VoiceDedupMerken($name, $argsJson, $ctx, (string)($antwort['sag'] ?? ''));
                }
            } elseif ($fnId !== '') {
                // Gescheitert heisst: ein ehrlicher zweiter Versuch darf laufen.
                $this->ReleaseAction('voice:' . $fnId);
            }
        }
        $this->VoiceLogEintrag($name, (string)($antwort['sag'] ?? ''), ($antwort['ok'] ?? false) === true);
        return $this->VoiceCap($antwort);
    }

    /* Fenster fuer die Inhaltssperre. Kurz genug, dass „setz noch eine Milch
       drauf" nach zwei Minuten wieder durchgeht, lang genug fuer den Fall, um
       den es geht: Antwort verloren, Modell fragt gleich nochmal. */
    private const VOICE_DEDUP_FENSTER = 90;

    /**
     * Ist das ein doppelter Aufruf? Dann die ERSTE Antwort noch einmal, sonst null.
     *
     * Zwei Ebenen, weil sie verschiedene Faelle treffen:
     *
     * 1. Die `call_id` des Modellaufrufs, ueber die vorhandene Aktionssperre
     *    (`ReserveAction`, 24 h): faengt eine doppelt ZUGESTELLTE Anfrage —
     *    dieselbe Anfrage zweimal, etwa weil der Transport sie wiederholt.
     * 2. Ein Fingerabdruck aus Werkzeug, Argumenten und Benutzer, 90 Sekunden:
     *    faengt den Fall, um den es im Plan eigentlich geht. Geht die Antwort
     *    verloren, laeuft die Werkzeugfrist ab und das Modell versucht es
     *    erneut — dann aber mit einer NEUEN call_id. Ebene 1 allein wuerde das
     *    also gar nicht sehen, und der Termin waere zweimal im Kalender.
     *
     * Die vorhandene Sperre laesst sich fuer Ebene 2 nicht nutzen: ihre
     * Haltbarkeit ist ein Tag (ACTION_DEDUP_TTL), damit waere „Milch" am Abend
     * blockiert, weil es morgens schon einmal draufstand.
     *
     * @param array<string,mixed> $ctx
     * @return array<string,mixed>|null
     */
    private function VoiceDoppelt(string $name, string $argsJson, array $ctx, string $fnId, bool $inhalt = true): ?array
    {
        if ($fnId !== '' && !$this->ReserveAction('voice:' . $fnId)) {
            return ['ok' => true, 'doppelt' => true,
                    'sag' => $this->Translate('I just did that — nothing was done twice.')];
        }
        if (!$inhalt) {
            return null;    // Geräte: nur die call_id zählt (Begründung in VoiceRunTool)
        }
        $topf = $this->VoiceDedupLesen();
        $eintrag = $topf[$this->VoiceDedupSchluessel($name, $argsJson, $ctx)] ?? null;
        if (!is_array($eintrag)) {
            return null;
        }
        $satz = trim((string)($eintrag['sag'] ?? ''));
        return ['ok' => true, 'doppelt' => true,
                'sag' => $satz !== '' ? $satz : $this->Translate('I just did that — nothing was done twice.')];
    }

    private function VoiceDedupSchluessel(string $name, string $argsJson, array $ctx): string
    {
        /* Argumente normalisiert: dasselbe Anliegen darf nicht an der
           Schluesselreihenfolge oder an Leerzeichen vorbeirutschen. */
        $args = json_decode($argsJson, true);
        if (is_array($args)) {
            ksort($args);
            $argsJson = (string)json_encode($args, JSON_UNESCAPED_UNICODE);
        }
        return substr(sha1($name . '|' . mb_strtolower(trim($argsJson)) . '|' . (string)($ctx['userId'] ?? '')), 0, 16);
    }

    /** @return array<string,array<string,mixed>> */
    private function VoiceDedupLesen(): array
    {
        $topf = json_decode((string)@$this->ReadAttributeString('VoiceDedup'), true);
        if (!is_array($topf)) {
            return [];
        }
        $jetzt = time();
        $frisch = [];
        foreach ($topf as $k => $e) {
            if (is_array($e) && ($jetzt - (int)($e['t'] ?? 0)) < self::VOICE_DEDUP_FENSTER) {
                $frisch[(string)$k] = $e;
            }
        }
        return $frisch;
    }

    private function VoiceDedupMerken(string $name, string $argsJson, array $ctx, string $sag): void
    {
        $topf = $this->VoiceDedupLesen();      // raeumt beim Lesen gleich auf
        $topf[$this->VoiceDedupSchluessel($name, $argsJson, $ctx)] = ['t' => time(), 'sag' => $sag];
        if (count($topf) > 40) {
            $topf = array_slice($topf, -40, null, true);
        }
        @$this->WriteAttributeString('VoiceDedup', (string)json_encode($topf, JSON_UNESCAPED_UNICODE));
    }

    // ------------------------------------------------------------------
    // Die Werkzeuge
    // ------------------------------------------------------------------

    /** @return array<string,mixed> */
    private function VoiceToolTag(array $args): array
    {
        $tage = $this->VoiceTagOffset((string)($args['tag'] ?? 'heute'));
        if ($tage === null) {
            return $this->VoiceErr('ungueltige_eingabe', $this->Translate('I can only look up to seven days ahead.'));
        }
        // BriefingCollect sammelt alles ohne KI-Aufruf — genau die Auskunft,
        // aus der das Modell die gestellte Frage beantwortet.
        $b = $this->BriefingCollect($tage);
        $deckel = static fn($v, int $n): array => array_slice(array_values(array_filter(
            is_array($v) ? array_map('strval', $v) : [], static fn(string $z): bool => trim($z) !== ''
        )), 0, $n);
        $ts = (int)strtotime('+' . $tage . ' day 12:00');
        return [
            'ok'  => true,
            // AUSGESCHRIEBEN, nicht als ISO-Datum: aus „2026-09-02" bastelte das
            // Modell eigene Kurzformen und las „Me 02.09.2026" vor.
            'tag'   => $this->VoiceGesprochenesDatum($ts),
            'datum' => date('Y-m-d', $ts),   // nur für weitere Werkzeugaufrufe
            'termine'      => $deckel($b['termine'] ?? [], 8),
            'aufgaben'     => $deckel($b['aufgaben'] ?? [], 8),
            'ueberfaellig' => $deckel($b['ueberfaellig'] ?? [], 5),
            'anlaesse'     => $deckel($b['geburtstage'] ?? [], 3),
            'schule'       => $deckel($b['schule'] ?? [], 4),
            'essen'        => $deckel($b['essen'] ?? [], 2),
            'einkauf'      => is_array($b['einkauf'] ?? null)
                ? $deckel($b['einkauf'], 2)
                : (trim((string)($b['einkauf'] ?? '')) !== '' ? [(string)$b['einkauf']] : []),
        ];
    }

    /** @return array<string,mixed> */
    private function VoiceToolEinkauf(array $args, array $ctx): array
    {
        $ziel = $this->VoiceListeFinden('shopping', $args['liste'] ?? null, $ctx);
        if (!($ziel['ok'] ?? false)) {
            return $ziel;
        }
        $items = json_decode((string)@SL_GetItems((int)$ziel['id']), true);
        if (!is_array($items)) {
            return $this->VoiceErr('nicht_bereit', $this->Translate('The shopping list is not answering right now.'));
        }
        $offenListe = [];
        $imWagen = 0;
        foreach ($items as $it) {
            if (!is_array($it)) {
                continue;
            }
            if (($it['inCart'] ?? false) === true) {
                $imWagen++;
                continue;
            }
            $name  = trim((string)($it['name'] ?? ''));
            $menge = trim((string)($it['amount'] ?? ''));
            if ($name !== '') {
                $offenListe[] = $menge !== '' ? ($name . ' (' . $menge . ')') : $name;
            }
        }
        $gesamt = count($offenListe);

        /* Nach EINEM Artikel gefragt: dann zaehlt die vollstaendige Antwort, nicht
           die Uebersicht. Gesucht wird im ganzen Bestand — auch im Wagen, denn
           „hab ich das schon?" ist dieselbe Frage. Ohne diesen Zweig kam die
           Liste auf 25 Artikel gekuerzt, und bei 150 Artikeln konnte das Modell
           nicht sagen, ob etwas drauf steht. */
        $suche = trim((string)($args['suche'] ?? ''));
        if ($suche !== '') {
            $treffer = [];
            foreach ($items as $it) {
                if (!is_array($it)) {
                    continue;
                }
                $name = trim((string)($it['name'] ?? ''));
                if ($name === '' || mb_stripos($name, $suche) === false) {
                    continue;
                }
                $menge = trim((string)($it['amount'] ?? ''));
                $treffer[] = [
                    'name'     => $name,
                    'menge'    => $menge,
                    'im_wagen' => ($it['inCart'] ?? false) === true,
                ];
            }
            $offeneTreffer = array_values(array_filter(
                $treffer,
                static fn(array $t): bool => $t['im_wagen'] !== true
            ));
            return [
                'ok'      => true,
                'liste'   => (string)$ziel['name'],
                'suche'   => $suche,
                'gefunden' => count($treffer),
                // Vollstaendig, nicht gekuerzt: ein Suchwort trifft selten hundert
                // Artikel, und eine halbe Antwort waere hier keine.
                'treffer' => array_slice($treffer, 0, 25),
                /* Was im Wagen liegt, ist erledigt — „steht auf der Liste"
                   waere dann falsch und schickte jemanden ein zweites Mal
                   danach los. Genannt wird darum der erste noch OFFENE Treffer;
                   liegt alles schon im Wagen, sagt die Antwort genau das. */
                'sag'     => $treffer === []
                    ? sprintf($this->Translate('%1$s is not on %2$s.'), $suche, (string)$ziel['name'])
                    : ($offeneTreffer === []
                        ? sprintf($this->Translate('%1$s is already in the cart on %2$s.'), $treffer[0]['name'], (string)$ziel['name'])
                        : sprintf($this->Translate('%1$s is on %2$s.'), $offeneTreffer[0]['name'], (string)$ziel['name'])),
            ];
        }

        $gezeigt = array_slice($offenListe, 0, 25);
        return [
            'ok'       => true,
            'liste'    => (string)$ziel['name'],
            'offen'    => $gesamt,
            'im_wagen' => $imWagen,
            'artikel'  => $gezeigt,
            'gekuerzt' => $gesamt > count($gezeigt),
            /* Der Hinweis gehoert MIT in die Antwort: sonst zaehlt das Modell die
               25 gezeigten Artikel auf und behauptet, das sei die Liste. */
            'hinweis'  => $gesamt > count($gezeigt)
                ? $this->Translate('Only the first items are listed — for a specific item ask with „suche".')
                : '',
            'sag'      => $gesamt === 0
                ? sprintf($this->Translate('Nothing left to buy on %s.'), (string)$ziel['name'])
                : sprintf($this->Translate('%d items still to buy on %s.'), $gesamt, (string)$ziel['name']),
        ];
    }

    /** @return array<string,mixed> */
    private function VoiceToolAufgaben(array $args, array $ctx): array
    {
        $ziel = $this->VoiceListeFinden('todo', $args['liste'] ?? null, $ctx);
        if (!($ziel['ok'] ?? false)) {
            return $ziel;
        }
        $st = json_decode((string)@TDL_GetAppState((int)$ziel['id']), true);
        $items = is_array($st) ? (($st['state'] ?? [])['items'] ?? null) : null;
        if (!is_array($items)) {
            return $this->VoiceErr('nicht_bereit', $this->Translate('The task list is not answering right now.'));
        }
        $filter = (string)($args['filter'] ?? 'offen');
        $heute  = date('Y-m-d');
        $raus   = [];
        foreach ($items as $it) {
            if (!is_array($it)) {
                continue;
            }
            $erledigt = ($it['done'] ?? false) === true;
            $due      = (int)($it['due'] ?? 0);
            $tag      = $due > 0 ? date('Y-m-d', $due) : '';
            $passt = match ($filter) {
                'alle'         => true,
                'heute'        => !$erledigt && $tag === $heute,
                'ueberfaellig' => !$erledigt && $tag !== '' && $tag < $heute,
                default        => !$erledigt,
            };
            if (!$passt) {
                continue;
            }
            $raus[] = [
                'titel'   => mb_substr(trim((string)($it['title'] ?? '')), 0, 60),
                'frist'   => $tag !== '' ? $tag : null,
                'wichtig' => (string)($it['priority'] ?? 'normal') === 'high',
            ];
        }
        $gesamt = count($raus);
        return [
            'ok'       => true,
            'liste'    => (string)$ziel['name'],
            'anzahl'   => $gesamt,
            'aufgaben' => array_slice($raus, 0, 20),
            'gekuerzt' => $gesamt > 20,
            'sag'      => $gesamt === 0
                ? $this->Translate('Nothing there — all done.')
                : sprintf($this->Translate('%d task(s) on %s.'), $gesamt, (string)$ziel['name']),
        ];
    }


    /**
     * Der Stundenplan EINES Tages — die Faecher, nicht nur die Schulzeit.
     *
     * `tag_uebersicht` nennt bisher nur, wie lange Schule ist („Tim bis
     * 13:00"). Die Frage „Was hat Tim am Dienstag fuer Unterricht?" braucht die
     * Faecher, und die stehen nur hier.
     *
     * Gelesen wird JE DATUM (STPL_GetPlanForDate), nicht aus dem Wochenplan:
     * nur der datierte Tag kennt Entfall und Vertretung, der Wochenplan ist
     * eine Vorlage. Und der Tag wird ueber sein DATUM gesucht, nicht ueber den
     * Wochentag: der Plan liefert die ganze Woche, und zwei Tage derselben
     * Woche tragen dieselbe Nummer.
     *
     * Instanzen wie beim Briefing (TimetableOwnInstances): wer fragt, will die
     * Antwort — auch wenn der Plan in der App ausgeblendet ist.
     *
     * @return array<string,mixed>
     */
    private function VoiceToolStundenplan(array $args, array $ctx): array
    {
        if (!function_exists('STPL_GetPlanForDate')) {
            return $this->VoiceErr('nicht_erlaubt', $this->Translate('There is no timetable here.'));
        }
        $datum = $this->VoicePlanTag((string)($args['tag'] ?? 'heute'));
        if ($datum === '') {
            return $this->VoiceErr('ungueltige_eingabe', $this->Translate('I did not understand the day.'));
        }
        $wunsch  = $this->VoiceNorm((string)($args['kind'] ?? ''));
        $tagName = $this->VoicePlanTagName($datum);

        $zeilen = [];
        $bekannt = [];
        foreach ($this->TimetableOwnInstances() as $id) {
            $plan = json_decode((string)@STPL_GetPlanForDate($id, $datum), true);
            if (!is_array($plan) || !is_array($plan['children'] ?? null)) {
                continue;
            }
            foreach ($plan['children'] as $kind) {
                if (!is_array($kind)) {
                    continue;
                }
                $name = trim((string)($kind['name'] ?? ''));
                if ($name === '' || isset($zeilen[$name])) {
                    continue;
                }
                $bekannt[$name] = true;
                if ($wunsch !== '') {
                    $k = $this->VoiceNorm($name);
                    // Teilwort in BEIDE Richtungen: gesagt wird „Tim", „der Tim"
                    // oder auch der ganze Name.
                    if (!str_contains($k, $wunsch) && !str_contains($wunsch, $k)) {
                        continue;
                    }
                }
                $tag = null;
                foreach ((array)($kind['days'] ?? []) as $t) {
                    if (is_array($t) && (string)($t['date'] ?? '') === $datum) {
                        $tag = $t;
                        break;
                    }
                }
                $zeilen[$name] = $this->VoiceStundenplanTag($name, $tag, $tagName);
            }
        }

        if ($bekannt === []) {
            return $this->VoiceErr('nicht_erlaubt', $this->Translate('There is no timetable here.'));
        }
        if ($zeilen === []) {
            return $this->VoiceErr('nicht_gefunden', sprintf(
                $this->Translate('I do not know a child called "%1$s". Known are: %2$s.'),
                trim((string)($args['kind'] ?? '')), implode(', ', array_keys($bekannt))));
        }
        return [
            'ok'     => true,
            'tag'    => $tagName,
            'kinder' => array_values($zeilen),
            /* Bei EINEM Kind ist die Zeile schon die Antwort. Bei mehreren nur
               die Zahl: die Zeilen stehen oben, und das Modell formuliert sie
               besser zusammen, als eine Aufzaehlung mit Semikolons klingt. */
            'sag'    => count($zeilen) === 1
                ? reset($zeilen)
                : sprintf($this->Translate('Timetable for %1$s, %2$d children.'),
                          $tagName, count($zeilen)),
        ];
    }

    /**
     * Ein Kind an einem Tag als SATZ. Die Reihenfolge folgt der Frage: erst,
     * ob ueberhaupt Schule ist, dann wie lange, dann die Faecher.
     *
     * Ferien und Feiertag schlagen den Unterricht — dieselbe Regel wie im
     * Wochenraster und im Briefing. Die Betreuung zaehlt NICHT als Unterricht,
     * wird aber genannt: „Wann hat Mia Schluss?" meint das Ende des Tages.
     *
     * @param array<string,mixed>|null $tag
     */
    /**
     * „08:00" → „8:00". Gesprochen gibt es keine fuehrende Null, und dieselbe
     * Entscheidung traegt schon die Faelligkeits-Leiter der Oberflaechen.
     */
    private function VoiceUhr(mixed $zeit): string
    {
        $t = trim((string)$zeit);
        return (string)preg_replace('/^0(\d:)/', '$1', $t);
    }

    private function VoiceStundenplanTag(string $name, ?array $tag, string $tagName): string
    {
        $frei = is_array($tag['holiday'] ?? null) ? $tag['holiday'] : null;
        if ($frei !== null) {
            $wort = trim((string)($frei['name'] ?? ''));
            if ($wort === '') {
                $wort = ($frei['public'] ?? false) === true
                    ? $this->Translate('a public holiday') : $this->Translate('school holidays');
            }
            return sprintf($this->Translate('%1$s has no school on %2$s — %3$s.'),
                           $name, $tagName, $wort);
        }
        $slots = array_values(array_filter((array)($tag['slots'] ?? []), 'is_array'));
        $betreuung = array_values(array_filter($slots,
            static fn(array $s): bool => ($s['care'] ?? false) === true));
        $unterricht = array_values(array_filter($slots,
            static fn(array $s): bool => ($s['care'] ?? false) !== true));
        if ($unterricht === []) {
            return sprintf($this->Translate('%1$s has no school on %2$s.'), $name, $tagName);
        }

        $faecher = [];
        $entfall = [];
        $vertretung = [];
        $stattfindend = [];
        foreach ($unterricht as $s) {
            $fach   = trim((string)($s['name'] ?? ''));
            $beginn = $this->VoiceUhr($s['start'] ?? '');
            $status = (string)($s['status'] ?? '');
            if ($fach === '') {
                continue;
            }
            /* Eine Pruefung schlaegt „Vertretung": dass es eine Klassenarbeit
               ist, ist die Auskunft, nicht wer sie beaufsichtigt (24.09.2026). */
            $pruefung = ($s['exam'] ?? false) === true;
            $titel = trim((string)($s['examTitle'] ?? ''));
            $was = $titel !== '' && mb_strtolower($titel) !== mb_strtolower($fach) ? $fach . ', ' . $titel : $fach;
            if ($status === 'entfall') {
                $entfall[] = $fach;
                // Entfallenes zaehlt nicht zur Schulzeit — sonst behauptete die
                // Antwort Unterricht bis 15 Uhr, obwohl die letzten zwei
                // Stunden ausfallen. Dieselbe Regel wie in TagesDauer.
                $faecher[] = $pruefung
                    ? sprintf($this->Translate('%1$s %2$s (exam cancelled)'), $beginn, $was)
                    : sprintf($this->Translate('%1$s %2$s (cancelled)'), $beginn, $fach);
                continue;
            }
            if ($pruefung) {
                $faecher[] = sprintf($this->Translate('%1$s %2$s (exam)'), $beginn, $was);
            } elseif ($status === 'vertretung') {
                $vertretung[] = $fach;
                $faecher[] = sprintf($this->Translate('%1$s %2$s (substitution)'), $beginn, $fach);
            } else {
                $faecher[] = trim($beginn . ' ' . $fach);
            }
            // Die Notiz der Lehrkraft haengt an der Stunde (24.09.2026).
            $notiz = trim((string)($s['notes'] ?? ''));
            if ($notiz !== '') {
                $faecher[count($faecher) - 1] .= ' — ' . sprintf($this->Translate('note: %s'),
                    UntisPruefungCalc::NotizKurz($notiz));
            }
            $stattfindend[] = $s;
        }
        if ($stattfindend === []) {
            return sprintf($this->Translate('%1$s has no lessons on %2$s — everything is cancelled: %3$s.'),
                           $name, $tagName, implode(', ', $entfall));
        }

        $von  = $this->VoiceUhr($stattfindend[0]['start'] ?? '');
        $bis  = $this->VoiceUhr($stattfindend[count($stattfindend) - 1]['end'] ?? '');
        $satz = sprintf($this->Translate('%1$s on %2$s, %3$d lesson(s) from %4$s to %5$s: %6$s'),
                        $name, $tagName, count($stattfindend), $von, $bis,
                        implode(', ', $faecher)) . '.';
        if ($betreuung !== []) {
            $satz .= ' ' . sprintf($this->Translate('Care until %s.'),
                                   $this->VoiceUhr($betreuung[count($betreuung) - 1]['end'] ?? ''));
        }
        return $satz;
    }

    /** @return array<string,mixed> */
    private function VoiceToolTermineLesen(array $args, array $ctx): array
    {
        $offset = $this->VoiceTagOffset((string)($args['von'] ?? 'heute'));
        if ($offset === null) {
            return $this->VoiceErr('ungueltige_eingabe', $this->Translate('I did not understand the date.'));
        }
        $tage = max(1, min(31, (int)($args['tage'] ?? 7)));
        $von = (int)strtotime(date('Y-m-d', strtotime('+' . $offset . ' day')) . ' 00:00');
        $bis = $von + $tage * 86400;
        $r = $this->CalHandleAction(['action' => 'events', 'from' => $von, 'to' => $bis]);
        if (($r['ok'] ?? false) !== true) {
            return $this->VoiceErr('nicht_bereit', $this->Translate('The calendar is not answering right now.'));
        }
        $suche = mb_strtolower(trim((string)($args['titel'] ?? '')));
        /* Die Namen kommen aus derselben Quelle wie im Briefing, damit „für wen
           ist der Termin" hier und dort dieselbe Antwort ergibt. */
        $mitglieder = $this->BriefingMembers();
        $termine = [];
        foreach ((array)($r['events'] ?? []) as $e) {
            if (!is_array($e)) {
                continue;
            }
            if (!$this->VoiceTerminImFenster($e, $von, $bis)) {
                continue;
            }
            if ($suche !== '' && mb_strpos(mb_strtolower(trim((string)($e['title'] ?? ''))), $suche) === false) {
                continue;
            }
            $termine[] = $this->VoiceTerminZeile($e, $mitglieder);
        }
        $gesamt = count($termine);
        $leer = $suche === ''
            ? $this->Translate('No appointments in that period.')
            : sprintf($this->Translate('No appointment called „%s" in that period.'), (string)$args['titel']);
        return [
            'ok'       => true,
            'zeitraum' => $tage === 1 ? date('d.m.', $von) : (date('d.m.', $von) . '–' . date('d.m.', $bis - 1)),
            'gesucht'  => $suche === '' ? null : (string)$args['titel'],
            'anzahl'   => $gesamt,
            'termine'  => array_slice($termine, 0, 20),
            'gekuerzt' => $gesamt > 20,
            'sag'      => $gesamt === 0 ? $leer
                : sprintf($this->Translate('%d appointment(s).'), $gesamt),
        ];
    }

    /**
     * Ein Datum, wie man es SAGT. „Mi 02.09." ist eine Anzeige-Konvention; im
     * Gespräch liest das Modell daraus eigene Abkürzungen zusammen — gemeldet
     * wurde „Me 02.09.2026" für einen Mittwoch (romanische Kurzform, weil es
     * ein rohes ISO-Datum bekam). Deshalb hier ausgeschrieben, und heute und
     * morgen heißen einfach so.
     */
    private function VoiceGesprochenesDatum(int $ts, bool $mitZeit = false, bool $ganztags = false): string
    {
        if ($ts <= 0) {
            return '';
        }
        $tag = date('Y-m-d', $ts);
        $wochentage = ['Sonntag', 'Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag'];
        $monate = ['', 'Januar', 'Februar', 'März', 'April', 'Mai', 'Juni',
                   'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'];
        if ($tag === date('Y-m-d')) {
            $wann = $this->Translate('today');
        } elseif ($tag === date('Y-m-d', (int)strtotime('+1 day'))) {
            $wann = $this->Translate('tomorrow');
        } elseif ($tag === date('Y-m-d', (int)strtotime('+2 days'))) {
            $wann = $this->Translate('the day after tomorrow');
        } else {
            $wann = $wochentage[(int)date('w', $ts)] . ', ' . (int)date('j', $ts) . '. ' . $monate[(int)date('n', $ts)];
        }
        if ($mitZeit && !$ganztags) {
            $wann .= ', ' . $this->VoiceGesprocheneUhrzeit($ts);
        }
        return $wann;
    }

    /**
     * Eine Uhrzeit, wie man sie SAGT: „18 Uhr", „18 Uhr 45".
     *
     * Eigene Funktion, weil sie an zwei Stellen gebraucht wird — Beginn und
     * Ende eines Termins. Stand sie nur im Datum, kam das Ende geschrieben
     * heraus („18 Uhr 45 bis 19:45"), und das liest sich vor wie zwei
     * verschiedene Sorten Angabe.
     */
    private function VoiceGesprocheneUhrzeit(int $ts): string
    {
        return (int)date('G', $ts) . ' Uhr'
             . ((int)date('i', $ts) !== 0 ? ' ' . date('i', $ts) : '');
    }

    /**
     * Ein Termin als sprachgerechte Zeile: „heute, 18 Uhr 45 bis 19:45 Powerfit 3
     * (Studio), für Anna, Max".
     *
     * Die PERSONEN gehören dazu: ohne sie konnte der Assistent die Frage „für wen
     * ist dieser Termin" nicht beantworten, obwohl die Zuordnung gepflegt war —
     * gemeldet am 10.09.2026. Sie steht im Gateway (CalMembers) und nicht im
     * Kalender, kommt aber in der Projektion mit; verloren ging sie erst hier.
     * Fehlt die Mitgliederliste, bleibt die Zeile wie zuvor.
     *
     * @param array<string,array{name:string}> $mitglieder id => Angaben, aus BriefingMembers()
     */
    private function VoiceTerminZeile(array $e, array $mitglieder = []): string
    {
        $start = (int)($e['start'] ?? 0);
        $ende  = (int)($e['end'] ?? 0);
        $ganz  = ($e['allDay'] ?? false) === true;
        $wann  = $this->VoiceGesprochenesDatum($start, true, $ganz)
               . ($ganz ? ' ' . $this->Translate('all day') : '');
        /* Ein Ende NUR, wenn es am selben Tag liegt. Eine Serie kann als EIN
           verschmolzener Datensatz ankommen — am 20.08.2026 lieferte der
           Kalender genau diesen Kurs von Do 20.08. 18:45 bis Do 03.09. 19:45.
           „bis 19:45" wäre dann eine Erfindung, und dieselbe Falle ist im
           Briefing schon dokumentiert. */
        if (!$ganz && $ende > $start && (int)date('Ymd', $ende) === (int)date('Ymd', $start)) {
            $wann .= ' ' . $this->Translate('until') . ' ' . $this->VoiceGesprocheneUhrzeit($ende);
        }
        $titel = trim((string)($e['title'] ?? ''));
        $ort   = trim((string)($e['location'] ?? ''));
        $wer   = $mitglieder === []
            ? '' : $this->BriefingNames((array)($e['members'] ?? []), $mitglieder);
        return trim($wann . ' ' . $titel . ($ort !== '' ? ' (' . $ort . ')' : ''))
            . ($wer !== '' ? ', ' . sprintf($this->Translate('for %s'), $wer) : '');
    }

    /**
     * Gehört der Termin in das abgefragte Fenster?
     *
     * Dieselbe Regel wie im Briefing, und aus demselben Grund: der Kalender
     * liefert alles, was das Fenster irgendwie berührt. Ein verschmolzener
     * Seriendatensatz, der VOR dem Fenster beginnt, stünde sonst mit einem
     * Datum aus der Vergangenheit in der Antwort — und das Modell liest es vor.
     *
     * Termine mit Uhrzeit gehören zu dem Tag, an dem sie BEGINNEN. Ganztägige
     * enden ausschließlich: einer, der auf Mitternacht endet, gehört nicht mehr
     * in den nächsten Tag.
     */
    private function VoiceTerminImFenster(array $e, int $von, int $bis): bool
    {
        $start = (int)($e['start'] ?? 0);
        if ($start <= 0) {
            return false;
        }
        if (($e['allDay'] ?? false) === true) {
            $ende = max((int)($e['end'] ?? 0), $start + 1);
            return $ende > $von && $start < $bis;
        }
        return $start >= $von && $start < $bis;
    }

    /** Nur Wochentag + Datum (+ Uhrzeit) eines Termins — ohne Titel, für Rückfragen. */
    private function VoiceTerminWann(array $e): string
    {
        return $this->VoiceGesprochenesDatum((int)($e['start'] ?? 0), true,
            ($e['allDay'] ?? false) === true);
    }

    /** @return array<string,mixed> */
    private function VoiceToolTerminAnlegen(array $args, array $ctx): array
    {
        $titel = trim((string)($args['titel'] ?? ''));
        if ($titel === '') {
            return $this->VoiceErr('ungueltige_eingabe', $this->Translate('The appointment needs a title.'));
        }
        $datum = trim((string)($args['datum'] ?? ''));
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $datum) !== 1) {
            return $this->VoiceErr('ungueltige_eingabe', $this->Translate('I need a date for the appointment.'));
        }
        $kal = $this->VoiceKalenderFinden($args['kalender'] ?? null);
        if (!($kal['ok'] ?? false)) {
            return $kal;
        }
        $von = trim((string)($args['von'] ?? ''));
        $ganztags = preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $von) !== 1;
        $event = [
            'title'    => $titel,
            'allDay'   => $ganztags,
            'start'    => $ganztags ? $datum : ($datum . 'T' . $von),
            'location' => trim((string)($args['ort'] ?? '')),
        ];
        $bis = trim((string)($args['bis'] ?? ''));
        if (!$ganztags && preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $bis) === 1) {
            $event['end'] = $datum . 'T' . $bis;
        }
        // Mitglieder-Zuweisung: der Kachel-Benutzer, wenn vorhanden.
        if (($ctx['userId'] ?? '') !== '') {
            $event['members'] = [(string)$ctx['userId']];
        }
        // Wiederholung? → recurrence-Feld; CalCreateEvent macht daraus eine echte
        // Serie (wo der Kalender das kann) oder eine Folge von Einzelterminen (bis 60).
        $freqMap = ['woechentlich' => 'weekly', 'zweiwoechentlich' => 'biweekly', 'monatlich' => 'monthly'];
        $wdh  = is_string($args['wiederholung'] ?? null) ? trim((string)$args['wiederholung']) : '';
        $freq = $freqMap[$wdh] ?? '';
        $serie  = false;
        $anzahl = 0;
        $bisDat = '';
        if ($freq !== '') {
            $anzahl = (int)($args['wiederhol_anzahl'] ?? 0);
            $bisDat = is_string($args['wiederhol_bis'] ?? null) ? trim((string)$args['wiederhol_bis']) : '';
            $rec = ['freq' => $freq];
            if ($anzahl > 1) {
                $rec['count'] = $anzahl;
            } elseif (preg_match('/^\d{4}-\d{2}-\d{2}$/', $bisDat) === 1) {
                $rec['until'] = $bisDat;
            } else {
                return $this->VoiceErr('ungueltige_eingabe', $this->Translate('For a repeating appointment I need how many times or an end date.'));
            }
            $event['recurrence'] = $rec;
            $serie = true;
        }
        $r = $this->CalHandleAction(['action' => 'create', 'calendarID' => (int)$kal['id'], 'event' => $event]);
        if (($r['ok'] ?? false) !== true) {
            $msg = (string)($r['error']['message'] ?? $this->Translate('The calendar rejected the appointment.'));
            return $this->VoiceErr((string)($r['error']['code'] ?? 'kalender_fehler'), $msg);
        }
        if ($serie) {
            $takt = $this->Translate(['woechentlich' => 'weekly', 'zweiwoechentlich' => 'every two weeks', 'monatlich' => 'monthly'][$wdh]);
            $umfang = $anzahl > 1
                ? sprintf($this->Translate('%d times'), $anzahl)
                : sprintf($this->Translate('until %s'), date('d.m.Y', (int)strtotime($bisDat)));
            $satz = sprintf($this->Translate('The series "%s" is set up in %s: %s, %s.'), $titel, (string)$kal['name'], $takt, $umfang);
            if (($r['capped'] ?? null) !== null) {
                $satz .= ' ' . sprintf($this->Translate('I set up at most %d dates.'), (int)$r['capped']);
            }
            return ['ok' => true, 'titel' => $titel, 'kalender' => (string)$kal['name'], 'serie' => true, 'sag' => $satz];
        }
        $wann = $ganztags ? ('am ' . date('d.m.', (int)strtotime($datum))) : ('am ' . date('d.m.', (int)strtotime($datum)) . ' um ' . $von);
        return [
            'ok'    => true,
            'titel' => $titel,
            'kalender' => (string)$kal['name'],
            'sag'   => sprintf($this->Translate('Appointment "%s" %s created in %s.'), $titel, $wann, (string)$kal['name']),
        ];
    }

    /**
     * Kalender nach Name oder Vorgabe (erster beschreibbarer). Nur beschreibbare
     * kommen infrage — ein Feiertagskalender lässt sich nicht bestücken.
     * @return array<string,mixed>
     */
    private function VoiceKalenderFinden(mixed $name): array
    {
        $r = $this->CalHandleAction(['action' => 'calendars']);
        $schreibbar = [];
        foreach ((array)($r['calendars'] ?? []) as $c) {
            if (is_array($c) && ($c['canWrite'] ?? false) === true) {
                $schreibbar[] = ['id' => (int)($c['id'] ?? 0), 'name' => (string)($c['name'] ?? '')];
            }
        }
        if ($schreibbar === []) {
            return $this->VoiceErr('nicht_erlaubt', $this->Translate('There is no writable calendar.'));
        }
        $such = is_string($name) ? trim($name) : '';
        if ($such === '') {
            return ['ok' => true] + $schreibbar[0];
        }
        $sn = $this->VoiceNorm($such);
        foreach ($schreibbar as $c) {
            $kn = $this->VoiceNorm($c['name']);
            if ($kn === $sn || str_contains($kn, $sn) || str_contains($sn, $kn)) {
                return ['ok' => true] + $c;
            }
        }
        $namen = array_map(static fn(array $c): string => $c['name'], $schreibbar);
        return [
            'ok' => false, 'error' => ['code' => 'unbekannter_kalender', 'message' => 'Kalender nicht gefunden'],
            'sag' => sprintf($this->Translate('Which calendar? There is: %s.'), implode(', ', $namen)),
        ];
    }

    /**
     * Einen Termin über seinen Titel in einem Zeitfenster auflösen — gemeinsam für
     * Ändern und Löschen. Ein klar genannter Tag grenzt eng ein (2 Tage), sonst wird
     * breit über die kommenden 31 Tage gesucht. Rückgabe: ['ok'=>true,'event'=>…]
     * oder die Fehlerform (mit `sag`); bei Mehrdeutigkeit tragen die Beispiele
     * Datum und Uhrzeit, weil gleiche Titel allein nicht unterscheiden.
     *
     * @return array<string,mixed>
     */
    private function VoiceTerminAufloesen(string $was, mixed $suchtag): array
    {
        $tag    = is_string($suchtag) ? trim($suchtag) : '';
        $offset = $tag !== '' ? $this->VoiceTagOffset($tag) : null;
        $eng    = $offset !== null;
        $startOff = $eng ? $offset : 0;
        $von = (int)strtotime(date('Y-m-d', (int)strtotime('+' . $startOff . ' day')) . ' 00:00');
        $bis = $von + ($eng ? 2 : 31) * 86400;

        $r = $this->CalHandleAction(['action' => 'events', 'from' => $von, 'to' => $bis]);
        if (($r['ok'] ?? false) !== true) {
            return $this->VoiceErr('nicht_bereit', $this->Translate('The calendar is not answering right now.'));
        }
        $kand = [];
        foreach ((array)($r['events'] ?? []) as $e) {
            if (is_array($e) && trim((string)($e['title'] ?? '')) !== '') {
                $kand[] = ['schluessel' => (string)($e['uid'] ?? $e['id'] ?? ''), 'titel' => (string)$e['title'], 'event' => $e];
            }
        }
        $erg = $this->VoiceAufloesen($was, $kand);
        /* Eine Wochenserie liefert fünf gleich heißende Treffer — „Kickboxen"
           kam als „Welchen Termin meinst du? Mi 02.09.; Mi 09.09.; …" zurück
           und war damit nicht löschbar. Tragen alle Treffer DENSELBEN Titel und
           gehören zu einer Serie, ist es EIN Termin: der nächste zählt, und
           worüber wirklich zu reden ist, ist die Reichweite (dieses Vorkommen
           oder die ganze Serie) — danach fragt der Aufrufer ohnehin. */
        if (($erg['status'] ?? '') === 'mehrdeutig') {
            $titel = null; $alleGleich = true; $alleSerie = true;
            foreach ($erg['treffer'] as $t) {
                $n = $this->VoiceNorm((string)$t['titel']);
                if ($titel === null) { $titel = $n; }
                if ($n !== $titel) { $alleGleich = false; }
                if ((((array)$t['event'])['recurring'] ?? false) !== true) { $alleSerie = false; }
            }
            if ($alleGleich && $alleSerie) {
                $sortiert = $erg['treffer'];
                usort($sortiert, static fn(array $a, array $b): int
                    => (int)(((array)$a['event'])['start'] ?? 0) <=> (int)(((array)$b['event'])['start'] ?? 0));
                return ['ok' => true, 'event' => (array)$sortiert[0]['event']];
            }
        }
        $fehler = $this->VoiceAufloeseFehler($erg, $was, $this->Translate('upcoming appointments'));
        if ($fehler !== null) {
            if (($erg['status'] ?? '') === 'mehrdeutig') {
                $mitgl = $this->BriefingMembers();
                $labels = array_map(
                    fn(array $t): string => $this->VoiceTerminZeile((array)$t['event'], $mitgl),
                    $erg['treffer']);
                $fehler['sag'] = sprintf($this->Translate('Which appointment do you mean? For example: %s.'), implode('; ', array_slice($labels, 0, 3)));
                $fehler['treffer'] = $labels;
            }
            return $fehler;
        }
        return ['ok' => true, 'event' => (array)$erg['treffer'][0]['event']];
    }

    /**
     * Einen bestehenden Termin über seinen Titel finden und ändern: verschieben
     * (Datum/Zeit), umbenennen, Ort setzen. Nur die gesetzten Felder ändern sich,
     * der Rest bleibt. Eine reine Zeitverschiebung erhält die Dauer. Serien werden
     * NUR als einzelnes Vorkommen angefasst (CalUpdateEvent-Vorgabe „occurrence");
     * lässt der Kalender das nicht zu, kommt eine verständliche Absage zurück.
     *
     * @return array<string,mixed>
     */
    private function VoiceToolTerminAendern(array $args, array $ctx): array
    {
        $welcher = trim((string)($args['welcher'] ?? ''));
        if ($welcher === '') {
            return $this->VoiceErr('ungueltige_eingabe', $this->Translate('Which appointment should I change?'));
        }

        $auf = $this->VoiceTerminAufloesen($welcher, $args['suchtag'] ?? null);
        if (($auf['ok'] ?? false) !== true) {
            return $auf;
        }
        $e = (array)$auf['event'];

        // Serientermin: erst den Umfang klären (nur dieses Vorkommen oder die ganze
        // Serie), solange er nicht feststeht.
        $serie  = ($e['recurring'] ?? false) === true;
        $umfang = is_string($args['umfang'] ?? null) ? trim((string)$args['umfang']) : '';
        if ($serie && $umfang === '') {
            return ['ok' => false, 'error' => ['code' => 'umfang_noetig', 'message' => 'scope required'],
                    'sag' => sprintf($this->Translate('This appointment repeats. Change just this one (%s) or the whole series?'), $this->VoiceTerminWann($e))];
        }
        $scope = ($serie && $umfang === 'serie') ? 'series' : 'occurrence';

        // Änderungswünsche einsammeln (null/leer = bleibt).
        $neuesDatum = is_string($args['neues_datum'] ?? null) ? trim((string)$args['neues_datum']) : '';
        $neueVon    = is_string($args['neue_von']    ?? null) ? trim((string)$args['neue_von'])    : '';
        $neueBis    = is_string($args['neue_bis']    ?? null) ? trim((string)$args['neue_bis'])    : '';
        $neuerTitel = is_string($args['neuer_titel'] ?? null) ? trim((string)$args['neuer_titel']) : '';
        $ortGesetzt = array_key_exists('neuer_ort', $args) && $args['neuer_ort'] !== null;
        $neuerOrt   = $ortGesetzt ? trim((string)$args['neuer_ort']) : '';

        $zeitMuster = '/^([01]\d|2[0-3]):([0-5]\d)$/';
        $tagMuster  = '/^\d{4}-\d{2}-\d{2}$/';
        if ($neuesDatum !== '' && preg_match($tagMuster, $neuesDatum) !== 1) {
            return $this->VoiceErr('ungueltige_eingabe', $this->Translate('I need a valid date (YYYY-MM-DD).'));
        }
        if (($neueVon !== '' && preg_match($zeitMuster, $neueVon) !== 1)
            || ($neueBis !== '' && preg_match($zeitMuster, $neueBis) !== 1)) {
            return $this->VoiceErr('ungueltige_eingabe', $this->Translate('I need a valid time (HH:MM).'));
        }
        if ($neuesDatum === '' && $neueVon === '' && $neueBis === '' && $neuerTitel === '' && !$ortGesetzt) {
            return $this->VoiceErr('ungueltige_eingabe', $this->Translate('What exactly should I change about the appointment?'));
        }

        // Alter Stand.
        $altStart = (int)($e['start'] ?? 0);
        $altEnde  = (int)($e['end'] ?? 0);
        $altGanz  = ($e['allDay'] ?? false) === true;
        if ($altStart <= 0) {
            return $this->VoiceErr('nicht_gefunden', $this->Translate('I cannot pin down that appointment.'));
        }

        // Neues Datum + Zeit. Eine Uhrzeit macht aus einem ganztägigen einen
        // Zeittermin; eine reine Verschiebung erhält die Dauer.
        $basisDatum = $neuesDatum !== '' ? $neuesDatum : date('Y-m-d', $altStart);
        $ganztags = $altGanz && $neueVon === '';
        if ($ganztags) {
            $startStr = $basisDatum;
            $endeStr  = '';
        } else {
            $zeit = $neueVon !== '' ? $neueVon : ($altGanz ? '09:00' : date('H:i', $altStart));
            $startStr = $basisDatum . 'T' . $zeit;
            $neuStartTs = (int)strtotime($startStr);
            if ($neueBis !== '') {
                $endeStr = $basisDatum . 'T' . $neueBis;
            } elseif (!$altGanz && $altEnde > $altStart) {
                $endeStr = date('Y-m-d\TH:i', $neuStartTs + ($altEnde - $altStart));   // Dauer erhalten
            } else {
                $endeStr = '';
            }
        }

        $neuTitel = $neuerTitel !== '' ? $neuerTitel : (string)($e['title'] ?? '');
        $neuOrt   = $ortGesetzt ? $neuerOrt : (string)($e['location'] ?? '');

        $event = [
            'id'             => (string)($e['id'] ?? ''),
            'uid'            => (string)($e['uid'] ?? ''),
            'startTimestamp' => $altStart,     // ORIGINAL — damit CalFindRaw den Datensatz trifft
            'title'          => $neuTitel,
            'allDay'         => $ganztags,
            'start'          => $startStr,
            'location'       => $neuOrt,
            'info'           => (string)($e['info'] ?? ''),
            'scope'          => $scope,   // nur bei Serien ausgewertet; sonst ignoriert
        ];
        if ($endeStr !== '') {
            $event['end'] = $endeStr;
        }

        $upd = $this->CalHandleAction(['action' => 'update', 'calendarID' => (int)($e['calendarID'] ?? 0), 'event' => $event]);
        if (($upd['ok'] ?? false) !== true) {
            $msg = (string)($upd['error']['message'] ?? $this->Translate('The calendar rejected the change.'));
            return $this->VoiceErr((string)($upd['error']['code'] ?? 'kalender_fehler'), $msg);
        }

        if ($scope === 'series') {
            return [
                'ok'    => true,
                'titel' => $neuTitel,
                'sag'   => sprintf($this->Translate('The whole series "%s" is updated.'), $neuTitel),
            ];
        }
        $neuStartTs = (int)strtotime($startStr);
        $wann = $ganztags
            ? ('am ' . date('d.m.', $neuStartTs))
            : ('am ' . date('d.m.', $neuStartTs) . ' um ' . date('H:i', $neuStartTs));
        return [
            'ok'    => true,
            'titel' => $neuTitel,
            'sag'   => sprintf($this->Translate('"%s" is now %s.'), $neuTitel, $wann)
                       . ($ortGesetzt && $neuOrt !== '' ? ' ' . sprintf($this->Translate('Location: %s.'), $neuOrt) : ''),
        ];
    }

    /**
     * Löschen — zweistufig und servererzeugt bestätigt. Der erste Aufruf löst das
     * Ziel auf und prägt eine Marke samt Rückfrage; erst der zweite Aufruf mit der
     * Marke führt aus. Die Rückfrage formuliert der SERVER (nicht das Modell, das
     * womöglich das falsche Ziel halluziniert), das Ziel klebt an der Marke, und ein
     * Stundendeckel bremst ein durchdrehendes Modell.
     *
     * @return array<string,mixed>
     */
    private function VoiceToolLoeschen(array $args, array $ctx): array
    {
        $marke = is_string($args['marke'] ?? null) ? trim((string)$args['marke']) : '';

        // ---- Zweiter Aufruf: Marke einlösen und ausführen ----
        if ($marke !== '') {
            $ziel = $this->VoiceMarkeEinloesen($marke);
            if ($ziel === null) {
                // NICHT auf eine frische Auflösung zurückfallen — sonst löschte ein
                // erfundener oder abgelaufener Code etwas Unbestätigtes.
                return $this->VoiceErr('marke_abgelaufen', $this->Translate('The confirmation has expired — please tell me again what to delete.'));
            }
            if (!$this->VoiceLoeschDeckelOffen()) {
                return $this->VoiceErr('loesch_deckel', $this->Translate('Too many deletions in a short time — please try again later.'));
            }
            return $this->VoiceLoeschAusfuehren($ziel);
        }

        // ---- Erster Aufruf: Ziel auflösen, Marke prägen, Rückfrage stellen ----
        $was     = trim((string)($args['was'] ?? ''));
        $bereich = trim((string)($args['bereich'] ?? ''));
        if ($was === '') {
            return $this->VoiceErr('ungueltige_eingabe', $this->Translate('What should I delete?'));
        }

        switch ($bereich) {
            case 'aufgabe':
                $liste = $this->VoiceListeFinden('todo', $args['liste'] ?? null, $ctx);
                if (!($liste['ok'] ?? false)) {
                    return $liste;
                }
                // null = auch erledigte: geloescht wird unabhaengig vom Zustand.
                $erg = $this->VoiceAufgabeAufloesen((int)$liste['id'], $was, null);
                $fehler = $this->VoiceAufloeseFehler($erg, $was, $this->Translate('tasks'));
                if ($fehler !== null) {
                    return $fehler;
                }
                $t = $erg['treffer'][0];
                $ziel = ['bereich' => 'aufgabe', 'tdl' => (int)$liste['id'], 'id' => (int)$t['schluessel'],
                         'titel' => (string)$t['titel'], 'liste' => (string)$liste['name']];
                $frage = sprintf($this->Translate('I will delete the task "%s" from %s. This cannot be undone. Shall I?'),
                                 (string)$t['titel'], (string)$liste['name']);
                break;

            case 'einkauf':
                $liste = $this->VoiceListeFinden('shopping', $args['liste'] ?? null, $ctx);
                if (!($liste['ok'] ?? false)) {
                    return $liste;
                }
                $items = json_decode((string)@SL_GetItems((int)$liste['id']), true);
                $kand = [];
                foreach ((array)$items as $it) {
                    if (is_array($it) && trim((string)($it['name'] ?? '')) !== '') {
                        $kand[] = ['schluessel' => (string)($it['id'] ?? ''), 'titel' => (string)$it['name']];
                    }
                }
                $erg = $this->VoiceAufloesen($was, $kand);
                $fehler = $this->VoiceAufloeseFehler($erg, $was, $this->Translate('items on the list'));
                if ($fehler !== null) {
                    return $fehler;
                }
                $t = $erg['treffer'][0];
                $ziel = ['bereich' => 'einkauf', 'sl' => (int)$liste['id'], 'id' => (string)$t['schluessel'],
                         'titel' => (string)$t['titel'], 'liste' => (string)$liste['name']];
                $frage = sprintf($this->Translate('I will remove "%s" from the shopping list %s. Shall I?'),
                                 (string)$t['titel'], (string)$liste['name']);
                break;

            case 'termin':
                // Kein Tagesfenster im Löschschema — breit suchen; bei mehreren
                // Treffern fragt die Auflösung mit Datum/Zeit nach.
                $auf = $this->VoiceTerminAufloesen($was, null);
                if (($auf['ok'] ?? false) !== true) {
                    return $auf;
                }
                $e = (array)$auf['event'];
                $serie  = ($e['recurring'] ?? false) === true;
                $umfang = is_string($args['umfang'] ?? null) ? trim((string)$args['umfang']) : '';
                // Serie: erst den Umfang klären, BEVOR eine Marke entsteht.
                if ($serie && $umfang === '') {
                    return ['ok' => false, 'error' => ['code' => 'umfang_noetig', 'message' => 'scope required'],
                            'sag' => sprintf($this->Translate('This appointment repeats. Delete just this one (%s) or the whole series?'), $this->VoiceTerminWann($e))];
                }
                $scope = ($serie && $umfang === 'serie') ? 'series' : 'occurrence';
                $ziel = ['bereich' => 'termin', 'cal' => (int)($e['calendarID'] ?? 0),
                         'id' => (string)($e['id'] ?? ''), 'uid' => (string)($e['uid'] ?? ''),
                         'startTimestamp' => (int)($e['start'] ?? 0), 'titel' => (string)($e['title'] ?? ''),
                         'serie' => $serie, 'scope' => $scope];
                $wann = $this->VoiceTerminWann($e);
                $frage = $scope === 'series'
                    ? sprintf($this->Translate('I will delete the WHOLE series "%s". This cannot be undone. Shall I?'), (string)($e['title'] ?? ''))
                    : ($serie
                        ? sprintf($this->Translate('I will delete this one occurrence of "%s" (%s); the rest of the series stays. Shall I?'), (string)($e['title'] ?? ''), $wann)
                        : sprintf($this->Translate('I will delete the appointment "%s" (%s). This cannot be undone. Shall I?'), (string)($e['title'] ?? ''), $wann));
                break;

            case 'notiz':
                $daten = $this->VoiceNotizDaten();
                if (($daten['ok'] ?? false) !== true) {
                    return $this->VoiceErr('nicht_bereit', $this->Translate('The notes are not available right now.'));
                }
                /* „liste" traegt bei Notizen den ORDNER beziehungsweise die
                   Person — dasselbe Feld, weil das Modell sonst zwei fast
                   gleiche Felder auseinanderhalten muesste. */
                $ordnerId = '';
                $ordnerName = '';
                $wo = is_string($args['liste'] ?? null) ? trim((string)$args['liste']) : '';
                if ($wo !== '') {
                    $o = $this->VoiceNotizOrdner($wo, $daten);
                    if (($o['ok'] ?? false) !== true) {
                        return $o;
                    }
                    $ordnerId = (string)$o['id'];
                    $ordnerName = (string)$o['name'];
                }
                $n = $this->VoiceNotizFinden($was, $ordnerId, $daten);
                if (($n['ok'] ?? false) !== true) {
                    return $n;
                }
                $ziel = ['bereich' => 'notiz', 'id' => (string)$n['id'], 'titel' => (string)$n['titel']];
                $frage = $ordnerName !== ''
                    ? sprintf($this->Translate('I will delete the note "%1$s" from %2$s. This cannot be undone. Shall I?'),
                              (string)$n['titel'], $ordnerName)
                    : sprintf($this->Translate('I will delete the note "%s". This cannot be undone. Shall I?'),
                              (string)$n['titel']);
                break;

            default:
                return $this->VoiceErr('ungueltige_eingabe', $this->Translate('I can only delete tasks, shopping items, appointments or notes.'));
        }

        $ttl = (($ziel['serie'] ?? false) === true) ? self::$VOICE_MARKE_TTL_SERIE : self::$VOICE_MARKE_TTL;
        $id = $this->VoiceMarkeErzeugen($ziel, $ttl);
        if ($id === '') {
            return $this->VoiceErr('intern', $this->Translate('Something went wrong — nothing was changed.'));
        }
        return ['ok' => false, 'error' => ['code' => 'bestaetigung_noetig', 'message' => 'confirmation required'],
                'marke' => $id, 'sag' => $frage];
    }

    /**
     * Führt eine bestätigte Löschung aus (Ziel kommt aus der Marke). Verlässt sich
     * NICHT auf das `ok` der Zielmodule (DeleteItem der Einkaufsliste verwirft es),
     * sondern liest gegen; protokolliert jede Löschung zusätzlich als KL_NOTIFY.
     *
     * @param array<string,mixed> $ziel
     * @return array<string,mixed>
     */
    private function VoiceLoeschAusfuehren(array $ziel): array
    {
        $titel   = (string)($ziel['titel'] ?? '');
        $bereich = (string)($ziel['bereich'] ?? '');
        try {
            switch ($bereich) {
                case 'aufgabe':
                    $tdl = (int)($ziel['tdl'] ?? 0);
                    $id  = (int)($ziel['id'] ?? 0);
                    @TDL_AppCall($tdl, 'DeleteItem', (string)json_encode(['id' => $id]));
                    if ($this->VoiceAufgabeExistiert($tdl, $id)) {
                        return $this->VoiceErr('nicht_geloescht', $this->Translate('I could not delete that — nothing was removed.'));
                    }
                    $satz = sprintf($this->Translate('The task "%s" is deleted.'), $titel);
                    break;

                case 'einkauf':
                    $sl = (int)($ziel['sl'] ?? 0);
                    $id = (string)($ziel['id'] ?? '');
                    @SL_AppCall($sl, 'DeleteItem', $id);   // ROHE id, kein JSON!
                    if ($this->VoiceArtikelExistiert($sl, $id)) {
                        return $this->VoiceErr('nicht_geloescht', $this->Translate('I could not delete that — nothing was removed.'));
                    }
                    $satz = sprintf($this->Translate('"%s" is off the list.'), $titel);
                    break;

                case 'termin':
                    $scope = (string)($ziel['scope'] ?? 'occurrence');
                    $r = $this->CalHandleAction(['action' => 'delete', 'calendarID' => (int)($ziel['cal'] ?? 0),
                        'event' => ['id' => (string)($ziel['id'] ?? ''), 'uid' => (string)($ziel['uid'] ?? ''),
                                    'startTimestamp' => (int)($ziel['startTimestamp'] ?? 0), 'scope' => $scope]]);
                    if (($r['ok'] ?? false) !== true) {
                        $msg = (string)($r['error']['message'] ?? $this->Translate('The calendar rejected the deletion.'));
                        return $this->VoiceErr((string)($r['error']['code'] ?? 'kalender_fehler'), $msg);
                    }
                    $satz = $scope === 'series'
                        ? sprintf($this->Translate('The whole series "%s" is deleted.'), $titel)
                        : sprintf($this->Translate('The appointment "%s" is deleted.'), $titel);
                    break;

                case 'notiz':
                    $id = (string)($ziel['id'] ?? '');
                    $r = $this->NotesHandleAction(['action' => 'noteDelete', 'id' => $id]);
                    // Auch hier gegenlesen statt dem ok zu glauben.
                    if (($r['ok'] ?? false) !== true || $this->VoiceNotizExistiert($id)) {
                        return $this->VoiceErr('nicht_geloescht', $this->Translate('I could not delete that — nothing was removed.'));
                    }
                    $satz = sprintf($this->Translate('The note "%s" is deleted.'), $titel);
                    break;

                default:
                    return $this->VoiceErr('intern', $this->Translate('Something went wrong — nothing was changed.'));
            }
        } catch (\Throwable $e) {
            $this->SendDebug('Voice', 'Löschen warf: ' . $e->getMessage(), 0);
            return $this->VoiceErr('nicht_geloescht', $this->Translate('I could not delete that — nothing was removed.'));
        }

        $this->VoiceLoeschZaehlen();
        $this->LogMessage(sprintf('SymDo Sprachdialog: gelöscht (%s) „%s"', $bereich, $titel), KL_NOTIFY);
        return ['ok' => true, 'geloescht' => $titel, 'sag' => $satz];
    }

    /** Existiert die Aufgabe noch? Gegenprobe nach dem Löschen (nie dem Ziel-ok glauben). */
    private function VoiceAufgabeExistiert(int $tdl, int $id): bool
    {
        $st = json_decode((string)@TDL_GetAppState($tdl), true);
        $items = is_array($st) ? (($st['state'] ?? [])['items'] ?? []) : [];
        foreach ((array)$items as $it) {
            if (is_array($it) && (int)($it['id'] ?? 0) === $id) {
                return true;
            }
        }
        return false;
    }

    /** Existiert die Notiz noch? Gegenprobe nach dem Löschen. */
    private function VoiceNotizExistiert(string $id): bool
    {
        $daten = $this->VoiceNotizDaten();
        foreach ((array)($daten['notes'] ?? []) as $n) {
            if (is_array($n) && (string)($n['id'] ?? '') === $id) {
                return true;
            }
        }
        return false;
    }

    /** Existiert der Artikel noch? Gegenprobe nach dem Löschen. */
    private function VoiceArtikelExistiert(int $sl, string $id): bool
    {
        $items = json_decode((string)@SL_GetItems($sl), true);
        foreach ((array)$items as $it) {
            if (is_array($it) && (string)($it['id'] ?? '') === $id) {
                return true;
            }
        }
        return false;
    }

    // ------------------------------------------------------------------
    // Essensplan
    // ------------------------------------------------------------------

    /** Die Essensplan-Instanz — die erste, mehrere je Haushalt sind kein Fall. */
    private function VoiceEssensplanId(): int
    {
        foreach ((array)@IPS_GetInstanceListByModuleID(self::MEALPLAN_MODULE_GUID) as $id) {
            return (int)$id;
        }
        return 0;
    }

    /**
     * Ein Tag für den Essensplan. Kennt mehr als VoiceTagOffset: auch
     * Wochentagsnamen („Donnerstag") und Daten bis drei Wochen voraus — ein
     * Wochenplan wird nun einmal für die Zukunft gemacht.
     *
     * @return string JJJJ-MM-TT, oder '' wenn unverständlich
     */
    /**
     * Der Ämtchenplan: wer an einem Tag (oder in der ganzen Woche) für was
     * zuständig ist — und ob es schon erledigt ist.
     *
     * Gelesen wird die Kachel-Nutzlast des Ämtchenplan-Moduls (`CHR_GetState`).
     * Sie trägt alles Nötige fertig gerechnet: die Plätze je Ämtchen mit ihrem
     * Wochentag, wer dran ist, und ob der Haken sitzt. Die Rotation ein zweites
     * Mal zu rechnen wäre eine zweite Wahrheit.
     *
     * @param array<string,mixed> $args
     * @param array<string,mixed> $ctx
     * @return array<string,mixed>
     */
    private function VoiceToolAemtchen(array $args, array $ctx): array
    {
        if (!function_exists('CHR_GetState')) {
            return $this->VoiceErr('nicht_erlaubt', $this->Translate('There is no chore plan here.'));
        }
        $ids = (array)@IPS_GetInstanceListByModuleID(self::VOICE_CHORES_GUID);
        if ($ids === []) {
            return $this->VoiceErr('nicht_erlaubt', $this->Translate('There is no chore plan here.'));
        }

        $wunschTag = trim((string)($args['tag'] ?? 'heute'));
        $ganzeWoche = $this->VoiceNorm($wunschTag) === 'woche'
            || $this->VoiceNorm($wunschTag) === 'diese woche';
        $datum = $ganzeWoche ? '' : $this->VoicePlanTag($wunschTag);
        if (!$ganzeWoche && $datum === '') {
            return $this->VoiceErr('ungueltige_eingabe', $this->Translate('I did not understand the day.'));
        }
        $wunschWer = $this->VoiceNorm((string)($args['person'] ?? ''));

        /* Die NAMEN kommen aus dem Gateway selbst, nicht aus der Kachel-Nutzlast.
           Grund: der Ämtchenplan holt sie seinerseits mit TGW_GetUsersForTile —
           also mit einem Ruf zurück in genau die Instanz, die hier gerade
           arbeitet. Symcon führt je Instanz eine Sache zur Zeit aus; der Rückruf
           kommt nicht durch, und der Plan fällt auf die Kennung zurück. Gemessen
           am 17.09.2026: „fa0ad897 ist dran mit Müll rausbringen". Hier liegen
           die Stammdaten ohnehin. */
        $namenKarte = [];
        foreach ($this->LoadUsers() as $u) {
            $namenKarte[(string)($u['id'] ?? '')] = trim((string)($u['name'] ?? ''));
        }

        $zeilen = [];
        $namen  = [];
        $offen  = 0;
        $fertig = 0;
        foreach ($ids as $id) {
            $stand = json_decode((string)@CHR_GetState((int)$id), true);
            if (!is_array($stand) || !is_array($stand['chores'] ?? null)) {
                continue;
            }
            $mitglieder = is_array($stand['members'] ?? null) ? $stand['members'] : [];
            $tage = is_array($stand['dayNames'] ?? null) ? $stand['dayNames'] : [];
            /* Die Wochenkennung IST das Startdatum der Woche. Damit wird aus
               einem Datum die Spalte — und aus einer Spalte wieder ein Tag. */
            $start = (string)($stand['week'] ?? '');
            $spalte = -1;
            if (!$ganzeWoche && $start !== '') {
                $abstand = (int)floor((strtotime($datum . ' 12:00') - strtotime($start . ' 12:00')) / 86400);
                if ($abstand < 0 || $abstand > 6) {
                    // Der Tag liegt nicht in der Woche, die der Plan gerade zeigt.
                    continue;
                }
                $spalte = $abstand;
            }
            foreach ($stand['chores'] as $a) {
                if (!is_array($a)) {
                    continue;
                }
                foreach ((array)($a['slots'] ?? []) as $platz) {
                    if (!is_array($platz)) {
                        continue;
                    }
                    $wer = (string)($platz['memberId'] ?? '');
                    $name = $namenKarte[$wer] ?? '';
                    if ($name === '') {
                        $name = trim((string)($mitglieder[$wer]['name'] ?? ''));
                    }
                    if ($name === $wer) {
                        // Der Plan konnte den Namen selbst nicht aufloesen.
                        $name = '';
                    }
                    if ($name !== '') {
                        /* Die bekannten Namen sammelt die GANZE Woche ein, nicht
                           nur der gefragte Tag: sonst hiesse „hat Tim heute was?"
                           an einem freien Tag „den kenne ich nicht". */
                        $namen[$name] = true;
                    }
                    if ($spalte >= 0 && (int)($platz['col'] ?? -1) !== $spalte) {
                        continue;
                    }
                    if ($wunschWer !== '') {
                        $k = $this->VoiceNorm($name);
                        // Teilwort in BEIDE Richtungen — wie beim Stundenplan.
                        if ($k === '' || (!str_contains($k, $wunschWer) && !str_contains($wunschWer, $k))) {
                            continue;
                        }
                    }
                    $erledigt = ($platz['done'] ?? false) === true;
                    $erledigt ? $fertig++ : $offen++;
                    $tagName = $ganzeWoche
                        ? (string)($tage[max(0, min(6, (int)($platz['col'] ?? 0)))] ?? '')
                        : '';
                    $zeilen[] = trim(($tagName !== '' ? $tagName . ': ' : '')
                        . sprintf($this->Translate('%1$s is on %2$s'), $name !== '' ? $name : '—',
                                  (string)($a['name'] ?? ''))
                        . ($erledigt ? ' (' . $this->Translate('already done') . ')' : ''));
                }
            }
        }

        if ($namen === [] && $zeilen === []) {
            return ['ok' => true, 'aemtchen' => [], 'offen' => 0, 'erledigt' => 0,
                    'sag' => $this->Translate('Nothing is due there.')];
        }
        if ($zeilen === []) {
            /* Zwei sehr verschiedene Faelle, und frueher klangen sie gleich:
               den Namen gibt es nicht — oder es gibt ihn, er hat nur an diesem
               Tag nichts. */
            $bekannt = false;
            foreach (array_keys($namen) as $name) {
                $k = $this->VoiceNorm($name);
                if ($wunschWer !== '' && $k !== ''
                    && (str_contains($k, $wunschWer) || str_contains($wunschWer, $k))) {
                    $bekannt = true;
                    break;
                }
            }
            if ($wunschWer === '' || $bekannt) {
                return ['ok' => true, 'aemtchen' => [], 'offen' => 0, 'erledigt' => 0,
                        'sag' => $this->Translate('Nothing is due there.')];
            }
            return $this->VoiceErr('nicht_gefunden', sprintf(
                $this->Translate('I do not know anyone called "%1$s" in the chore plan. Known are: %2$s.'),
                trim((string)($args['person'] ?? '')), implode(', ', array_keys($namen))));
        }
        /* Hoechstens 25 Zeilen: eine ganze Woche mit fuenf Aemtchen an sieben
           Tagen waere sonst eine Vorlesung. */
        $gekuerzt = count($zeilen) > 25;
        if ($gekuerzt) {
            $zeilen = array_slice($zeilen, 0, 25);
        }
        return [
            'ok'       => true,
            'aemtchen' => $zeilen,
            'offen'    => $offen,
            'erledigt' => $fertig,
            'gekuerzt' => $gekuerzt,
            /* Eine einzelne Zeile IST die Antwort; bei mehreren formuliert das
               Modell aus den Zeilen oben besser, als eine Aufzaehlung klingt. */
            'sag'      => count($zeilen) === 1
                ? $zeilen[0]
                : sprintf($this->Translate('%1$d chores, %2$d of them still open.'),
                          $fertig + $offen, $offen),
        ];
    }

    private function VoicePlanTag(string $tag): string
    {
        $t = $this->VoiceNorm($tag);
        if ($t === '' || $t === 'heute') {
            return date('Y-m-d');
        }
        if ($t === 'morgen') {
            return date('Y-m-d', (int)strtotime('+1 day'));
        }
        if ($t === 'uebermorgen') {
            return date('Y-m-d', (int)strtotime('+2 days'));
        }
        $wochentage = ['montag' => 1, 'dienstag' => 2, 'mittwoch' => 3, 'donnerstag' => 4,
                       'freitag' => 5, 'samstag' => 6, 'sonnabend' => 6, 'sonntag' => 7];
        foreach ($wochentage as $name => $nr) {
            if ($t === $name || $t === ('naechsten ' . $name) || $t === ('am ' . $name)) {
                // Heute zählt mit: „am Dienstag" an einem Dienstag meint heute.
                $heute = (int)date('N');
                $diff  = ($nr - $heute + 7) % 7;
                if (str_starts_with($t, 'naechsten') && $diff === 0) {
                    $diff = 7;
                }
                return date('Y-m-d', (int)strtotime('+' . $diff . ' days'));
            }
        }
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $t, $m) === 1
            && checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
            $diff = (int)floor((strtotime($t . ' 12:00') - strtotime(date('Y-m-d') . ' 12:00')) / 86400);
            return ($diff >= -7 && $diff <= 21) ? $t : '';
        }
        return '';
    }

    /** Wie ein Tag im Gespräch heißt: „heute", „morgen" oder „Do 04.09.". */
    private function VoicePlanTagName(string $datum): string
    {
        return $this->VoiceGesprochenesDatum((int)strtotime($datum . ' 12:00'));
    }

    /** @return array<string,mixed> */
    private function VoiceToolEssensplanLesen(array $args, array $ctx): array
    {
        $mpl = $this->VoiceEssensplanId();
        if ($mpl === 0 || !function_exists('MPL_GetMealForDate')) {
            return $this->VoiceErr('nicht_erlaubt', $this->Translate('There is no meal plan here.'));
        }
        $start = $this->VoicePlanTag((string)($args['von'] ?? 'heute'));
        if ($start === '') {
            return $this->VoiceErr('ungueltige_eingabe', $this->Translate('I did not understand the day.'));
        }
        $tage = max(1, min(14, (int)($args['tage'] ?? 7)));
        $zeilen = [];
        $geplant = 0;
        for ($i = 0; $i < $tage; $i++) {
            $datum = date('Y-m-d', (int)strtotime($start . ' +' . $i . ' day'));
            $g = json_decode((string)@MPL_GetMealForDate($mpl, $datum), true);
            $titel = is_array($g) ? trim((string)($g['title'] ?? '')) : '';
            if ($titel !== '') {
                $geplant++;
                $zeilen[] = $this->VoicePlanTagName($datum) . ': ' . $titel;
            }
        }
        return [
            'ok'      => true,
            'anzahl'  => $geplant,
            'gerichte'=> $zeilen,
            'sag'     => $geplant === 0
                ? ($tage === 1
                    ? sprintf($this->Translate('Nothing is planned for %s.'), $this->VoicePlanTagName($start))
                    : $this->Translate('Nothing is planned in that period.'))
                : ($geplant === 1 ? $zeilen[0]
                    : sprintf($this->Translate('%d days are planned.'), $geplant)),
        ];
    }

    /** @return array<string,mixed> */
    private function VoiceToolEssenPlanen(array $args, array $ctx): array
    {
        $mpl = $this->VoiceEssensplanId();
        if ($mpl === 0) {
            return $this->VoiceErr('nicht_erlaubt', $this->Translate('There is no meal plan here.'));
        }
        $datum = $this->VoicePlanTag((string)($args['tag'] ?? ''));
        if ($datum === '') {
            return $this->VoiceErr('ungueltige_eingabe', $this->Translate('For which day?'));
        }
        $tagName = $this->VoicePlanTagName($datum);
        $gericht = is_string($args['gericht'] ?? null) ? trim((string)$args['gericht']) : '';

        // Leer heißt: den Tag streichen.
        if ($gericht === '') {
            @IPS_RequestAction($mpl, 'SetMeal', (string)json_encode(
                ['date' => $datum, 'listId' => '', 'text' => ''], JSON_UNESCAPED_UNICODE));
            return ['ok' => true, 'tag' => $tagName,
                    'sag' => sprintf($this->Translate('%s is cleared from the meal plan.'), $tagName)];
        }

        /* Erst unter den gespeicherten Rezepten suchen: nur so hängen später die
           Zutaten am Tag. Findet sich keins, ist es freier Text — „Reste" oder
           „Essen gehen" sind gewollte Einträge, kein Fehler. */
        $listId = '';
        $titel  = $gericht;
        $slId   = (int)@IPS_GetProperty($mpl, 'ShoppingListInstanceID');
        if ($slId > 0) {
            /* VoiceRezeptFinden liefert einen STATUS, keine Trefferliste — ein
               count() darauf zaehlt die Schluessel des Statusfeldes und ergibt
               Unsinn (gemessen: „Reste" landete in der Mehrdeutigkeits-Antwort
               statt als Freitext). */
            $erg = $this->VoiceRezeptFinden($rezepte = $this->VoiceRezeptListe($slId), $gericht);
            $status = (string)($erg['status'] ?? 'nichts');
            if ($status === 'mehrdeutig') {
                return $this->VoiceRezeptMehrdeutig($erg, $gericht);
            }
            if ($status === 'eindeutig' && is_array($erg['rezept'] ?? null)) {
                $listId = (string)$erg['rezept']['id'];
                $titel  = (string)$erg['rezept']['name'];
            }
            // 'nichts' → bleibt Freitext. „Reste" oder „Essen gehen" sind
            // gewollte Eintraege und kein Fehler.
        }
        @IPS_RequestAction($mpl, 'SetMeal', (string)json_encode(
            ['date' => $datum, 'listId' => $listId, 'text' => $listId === '' ? $titel : ''],
            JSON_UNESCAPED_UNICODE));
        return [
            'ok'      => true,
            'tag'     => $tagName,
            'gericht' => $titel,
            'rezept'  => $listId !== '',
            'sag'     => sprintf($this->Translate('%s: %s is on the meal plan.'), $tagName, $titel),
        ];
    }

    // ------------------------------------------------------------------
    // Notizen
    // ------------------------------------------------------------------

    /** Bestand (Ordner, Notizen, Mitglied→Ordner) über NotesHandleAction 'list'. */
    private function VoiceNotizDaten(): array
    {
        $r = $this->NotesHandleAction(['action' => 'list']);
        if (($r['ok'] ?? false) !== true) {
            return ['ok' => false];
        }
        /* ARCHIVIERTE Notizen bleiben draussen. Sie stehen auf der Klassenseite
           nicht mehr — ihr Inhalt ist ueberholt, und im Gespraech waere „laut
           deinen Notizen …" mit einer abgelaufenen Karte schlimmer als keine
           Antwort. Sichtbar sind sie nur noch im Archiv der App. Hier gefiltert
           und nicht in der Projektion, weil die App sie ja zeigen soll. */
        $notizen = is_array($r['notes'] ?? null) ? $r['notes'] : [];
        $notizen = array_values(array_filter($notizen,
            static fn($n): bool => is_array($n) && (int)($n['archived'] ?? 0) <= 0));
        return [
            'ok'      => true,
            'folders' => is_array($r['folders'] ?? null) ? $r['folders'] : [],
            'notes'   => $notizen,
            'memberFolders' => (array)($r['memberFolders'] ?? []),
        ];
    }

    /**
     * Person/Ordner-Name → Ordner. Trifft Mitglieder-Ordner (nach dem Namen des
     * Mitglieds) wie gewöhnliche Ordner. @return array{ok:bool, id?:string, name?:string}
     * oder die Fehlerform mit `sag`.
     */
    private function VoiceNotizOrdner(string $person, array $daten): array
    {
        $kand = [];
        foreach ($daten['folders'] as $f) {
            if (is_array($f) && trim((string)($f['name'] ?? '')) !== '') {
                $kand[] = ['schluessel' => (string)($f['id'] ?? ''), 'titel' => (string)$f['name']];
            }
        }
        $erg = $this->VoiceAufloesen($person, $kand);
        $fehler = $this->VoiceAufloeseFehler($erg, $person, $this->Translate('folders'));
        if ($fehler !== null) {
            return $fehler;
        }
        $t = $erg['treffer'][0];
        return ['ok' => true, 'id' => (string)$t['schluessel'], 'name' => (string)$t['titel']];
    }

    private function VoiceNotizOrdnerName(string $fid, array $daten): string
    {
        foreach ($daten['folders'] as $f) {
            if (is_array($f) && (string)($f['id'] ?? '') === $fid) {
                return (string)($f['name'] ?? '');
            }
        }
        return '';
    }

    /**
     * Eine Notiz über Titel/Stichwort finden, optional auf einen Ordner begrenzt.
     * @return array{ok:bool, id?:string, titel?:string} oder die Fehlerform.
     */
    private function VoiceNotizFinden(string $welche, string $folderId, array $daten): array
    {
        $kand = [];
        foreach ($daten['notes'] as $n) {
            if (!is_array($n)) {
                continue;
            }
            if ($folderId !== '' && (string)($n['folderId'] ?? '') !== $folderId) {
                continue;
            }
            $titel = trim((string)($n['title'] ?? ''));
            if ($titel === '') {
                $titel = trim((string)($n['preview'] ?? ''));
            }
            if ($titel !== '') {
                $kand[] = ['schluessel' => (string)($n['id'] ?? ''), 'titel' => $titel];
            }
        }
        $erg = $this->VoiceAufloesen($welche, $kand);
        $fehler = $this->VoiceAufloeseFehler($erg, $welche, $this->Translate('notes'));
        if ($fehler !== null) {
            return $fehler;
        }
        $t = $erg['treffer'][0];
        return ['ok' => true, 'id' => (string)$t['schluessel'], 'titel' => (string)$t['titel']];
    }

    /** @return array<string,mixed> */
    private function VoiceToolNotizenLesen(array $args, array $ctx): array
    {
        $daten = $this->VoiceNotizDaten();
        if (($daten['ok'] ?? false) !== true) {
            return $this->VoiceErr('nicht_bereit', $this->Translate('The notes are not available right now.'));
        }
        $person = is_string($args['person'] ?? null) ? trim((string)$args['person']) : '';
        $folderId = '';
        if ($person !== '') {
            $o = $this->VoiceNotizOrdner($person, $daten);
            if (($o['ok'] ?? false) !== true) {
                return $o;
            }
            $folderId = (string)$o['id'];
        }
        $namen = [];
        foreach ($daten['folders'] as $f) {
            if (is_array($f)) {
                $namen[(string)($f['id'] ?? '')] = (string)($f['name'] ?? '');
            }
        }
        $suche = is_string($args['suche'] ?? null) ? trim((string)$args['suche']) : '';
        $sn = $this->VoiceNorm($suche);
        $liste = [];
        foreach ($daten['notes'] as $n) {
            if (!is_array($n)) {
                continue;
            }
            if ($folderId !== '' && (string)($n['folderId'] ?? '') !== $folderId) {
                continue;
            }
            $titel = trim((string)($n['title'] ?? ''));
            $vorschau = trim((string)($n['preview'] ?? ''));
            if ($sn !== '' && !str_contains($this->VoiceNorm($titel . ' ' . $vorschau), $sn)) {
                continue;
            }
            $zeile = $titel !== '' ? $titel : $vorschau;
            if ($titel !== '' && $vorschau !== '') {
                $zeile .= ' — ' . $vorschau;
            }
            $ordner = $namen[(string)($n['folderId'] ?? '')] ?? '';
            if ($person === '' && $ordner !== '') {
                $zeile .= ' [' . $ordner . ']';
            }
            $liste[] = $zeile;
        }
        $gesamt = count($liste);
        return [
            'ok'      => true,
            'anzahl'  => $gesamt,
            'notizen' => array_slice($liste, 0, 20),
            'gekuerzt' => $gesamt > 20,
            'sag'     => $gesamt === 0
                ? $this->Translate('No notes found.')
                : sprintf($this->Translate('%d note(s).'), $gesamt),
        ];
    }

    /** @return array<string,mixed> */
    private function VoiceToolNotizAnlegen(array $args, array $ctx): array
    {
        $titel = trim((string)($args['titel'] ?? ''));
        $text  = trim((string)($args['text'] ?? ''));
        if ($titel === '' && $text === '') {
            return $this->VoiceErr('ungueltige_eingabe', $this->Translate('The note needs some content.'));
        }
        $daten = $this->VoiceNotizDaten();
        if (($daten['ok'] ?? false) !== true) {
            return $this->VoiceErr('nicht_bereit', $this->Translate('The notes are not available right now.'));
        }
        $person = is_string($args['person'] ?? null) ? trim((string)$args['person']) : '';
        if ($person !== '') {
            $o = $this->VoiceNotizOrdner($person, $daten);
            if (($o['ok'] ?? false) !== true) {
                return $o;
            }
            $fid = (string)$o['id'];
            $ordner = (string)$o['name'];
        } else {
            // Vorgabe: der Ordner des Kachel-Benutzers.
            $uid = (string)($ctx['userId'] ?? '');
            $fid = (string)($daten['memberFolders'][$uid] ?? '');
            if ($fid === '') {
                return $this->VoiceErr('ordner_unklar', $this->Translate('Whose folder should the note go in?'));
            }
            $ordner = $this->VoiceNotizOrdnerName($fid, $daten);
        }
        $r = $this->NotesHandleAction(['action' => 'noteCreate', 'folderId' => $fid, 'title' => $titel, 'text' => $text]);
        if (($r['ok'] ?? false) !== true) {
            return $this->VoiceErr((string)($r['error']['code'] ?? 'notiz_fehler'), $this->Translate('The note could not be saved.'));
        }
        $echt = (string)($r['note']['title'] ?? $titel);
        return [
            'ok'     => true,
            'titel'  => $echt,
            'ordner' => $ordner,
            'sag'    => sprintf($this->Translate('The note "%s" is in %s\'s folder now.'), $echt, $ordner),
        ];
    }

    /** @return array<string,mixed> */
    private function VoiceToolNotizAendern(array $args, array $ctx): array
    {
        $welche = trim((string)($args['welche'] ?? ''));
        if ($welche === '') {
            return $this->VoiceErr('ungueltige_eingabe', $this->Translate('Which note should I change?'));
        }
        $daten = $this->VoiceNotizDaten();
        if (($daten['ok'] ?? false) !== true) {
            return $this->VoiceErr('nicht_bereit', $this->Translate('The notes are not available right now.'));
        }
        $person = is_string($args['person'] ?? null) ? trim((string)$args['person']) : '';
        $folderId = '';
        if ($person !== '') {
            $o = $this->VoiceNotizOrdner($person, $daten);
            if (($o['ok'] ?? false) !== true) {
                return $o;
            }
            $folderId = (string)$o['id'];
        }
        $f = $this->VoiceNotizFinden($welche, $folderId, $daten);
        if (($f['ok'] ?? false) !== true) {
            return $f;
        }
        $update = ['action' => 'noteUpdate', 'id' => (string)$f['id']];
        $etwas = false;
        $zielOrdner = '';
        $neuerTitel = is_string($args['neuer_titel'] ?? null) ? trim((string)$args['neuer_titel']) : '';
        $neuerText  = is_string($args['neuer_text'] ?? null) ? trim((string)$args['neuer_text']) : '';
        $neuePerson = is_string($args['neue_person'] ?? null) ? trim((string)$args['neue_person']) : '';
        if ($neuerTitel !== '') {
            $update['title'] = $neuerTitel;
            $etwas = true;
        }
        if ($neuerText !== '') {
            $update['text'] = $neuerText;
            $etwas = true;
        }
        if ($neuePerson !== '') {
            $o = $this->VoiceNotizOrdner($neuePerson, $daten);
            if (($o['ok'] ?? false) !== true) {
                return $o;
            }
            $update['folderId'] = (string)$o['id'];
            $zielOrdner = (string)$o['name'];
            $etwas = true;
        }
        if (!$etwas) {
            return $this->VoiceErr('ungueltige_eingabe', $this->Translate('What should I change about the note?'));
        }
        $r = $this->NotesHandleAction($update);
        if (($r['ok'] ?? false) !== true) {
            return $this->VoiceErr((string)($r['error']['code'] ?? 'notiz_fehler'), $this->Translate('The note could not be changed.'));
        }
        $titelNachher = (string)($r['note']['title'] ?? $f['titel']);
        return [
            'ok'    => true,
            'titel' => $titelNachher,
            'sag'   => $zielOrdner !== ''
                ? sprintf($this->Translate('The note "%s" is now in %s.'), $titelNachher, $zielOrdner)
                : sprintf($this->Translate('The note "%s" is updated.'), $titelNachher),
        ];
    }

    /**
     * Eine kurze Mitteilung als Push verschicken — an alle Geraete des
     * Haushalts oder an die einer Person.
     *
     * Der Push ist die einzige Stelle, an der der Sprachdialog aus dem Haus
     * heraus etwas an FREMDE Geraete schickt. Deshalb drei Riegel: 200 Zeichen
     * hart gekappt, der Empfaenger wird gegen die Mitgliederliste aufgeloest
     * (kein Durchreichen eines Namens aus dem Modell), und wenn kein Geraet
     * angemeldet ist, wird das ehrlich gesagt statt Erfolg zu melden.
     *
     * @return array<string,mixed>
     */
    private function VoiceToolNachricht(array $args, array $ctx): array
    {
        $text = trim((string)($args['text'] ?? ''));
        if ($text === '') {
            return $this->VoiceErr('ungueltige_eingabe', $this->Translate('What should the message say?'));
        }
        if (mb_strlen($text) > 200) {
            $text = rtrim(mb_substr($text, 0, 200));
        }
        $titel = is_string($args['titel'] ?? null) ? trim((string)$args['titel']) : '';
        if ($titel === '') {
            $titel = 'SymDo';
        }

        $an = is_string($args['an'] ?? null) ? trim((string)$args['an']) : '';
        $userId = '';
        $wer    = '';
        if ($an !== '') {
            $kand = [];
            try {
                foreach ($this->LoadUsers() as $u) {
                    $n = trim((string)($u['name'] ?? ''));
                    if ($n !== '') {
                        $kand[] = ['schluessel' => (string)($u['id'] ?? ''), 'titel' => $n];
                    }
                }
            } catch (\Throwable $e) {
                $kand = [];
            }
            $erg = $this->VoiceAufloesen($an, $kand);
            $fehler = $this->VoiceAufloeseFehler($erg, $an, $this->Translate('household members'));
            if ($fehler !== null) {
                return $fehler;
            }
            $userId = (string)$erg['treffer'][0]['schluessel'];
            $wer    = (string)$erg['treffer'][0]['titel'];
        }

        try {
            $gesendet = $this->SendPush($titel, $text, $userId, '');
        } catch (\Throwable $e) {
            $this->SendDebug('Voice', 'Push warf: ' . $e->getMessage(), 0);
            return $this->VoiceErr('nicht_gesendet', $this->Translate('The message could not be sent.'));
        }
        if ($gesendet <= 0) {
            /* Kein angemeldetes Geraet ist kein Fehler des Nutzers, aber auch
               kein Erfolg — sonst glaubt er, die Nachricht sei angekommen. */
            return [
                'ok' => false, 'error' => ['code' => 'kein_geraet', 'message' => 'no device registered'],
                'sag' => $wer !== ''
                    ? sprintf($this->Translate('%s has no device registered for messages yet.'), $wer)
                    : $this->Translate('No device is registered for messages yet.'),
            ];
        }
        return [
            'ok'       => true,
            'gesendet' => $gesendet,
            'an'       => $wer,
            'sag'      => $wer !== ''
                ? sprintf($this->Translate('Message sent to %s.'), $wer)
                : $this->Translate('Message sent to everyone.'),
        ];
    }

    /** @return array<string,mixed> */
    private function VoiceToolEinkaufHinzu(array $args, array $ctx): array
    {
        $ziel = $this->VoiceListeFinden('shopping', $args['liste'] ?? null, $ctx);
        if (!($ziel['ok'] ?? false)) {
            return $ziel;
        }
        $artikel = is_array($args['artikel'] ?? null) ? $args['artikel'] : [];
        if ($artikel === []) {
            return $this->VoiceErr('ungueltige_eingabe', $this->Translate('I did not catch any item.'));
        }
        $namen = [];
        $n = 0;
        foreach (array_slice($artikel, 0, 20) as $a) {
            if (!is_array($a)) {
                continue;
            }
            $name = trim((string)($a['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $menge = trim((string)($a['menge'] ?? ''));
            $info  = trim((string)($a['info'] ?? ''));
            // Menge aus dem Namen ziehen: „2 Liter Milch" gehört getrennt, auch
            // wenn das Modell alles in den Namen geschrieben hat. Ein dabei
            // abgetrenntes Gebinde („Dosen") wird zur Zusatzinfo, falls das
            // Modell keine eigene lieferte — so landet „5 Dosen Cola im Karton"
            // als Cola / 5 / „Dosen im Karton" statt im Titel.
            [$name, $menge, $gebinde] = $this->VoiceMengeTrennen($name, $menge);
            if ($info === '' && $gebinde !== '') {
                $info = $gebinde;
            }
            // AppCall AddItem nimmt {name, category, amount, notes} — feldweise.
            @SL_AppCall((int)$ziel['id'], 'AddItem', (string)json_encode(
                ['name' => $name, 'category' => '', 'amount' => $menge, 'notes' => $info],
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            $etikett = $name;
            if ($menge !== '') {
                $etikett .= ' (' . $menge . ')';
            }
            if ($info !== '') {
                $etikett .= ' – ' . $info;
            }
            $namen[] = $etikett;
            $n++;
        }
        if ($n === 0) {
            return $this->VoiceErr('ungueltige_eingabe', $this->Translate('I did not catch any item.'));
        }
        return [
            'ok'    => true,
            'liste' => (string)$ziel['name'],
            'anzahl'=> $n,
            'sag'   => $n === 1
                ? sprintf($this->Translate('%s is on %s now.'), $namen[0], (string)$ziel['name'])
                : sprintf($this->Translate('%d items are on %s now: %s.'), $n, (string)$ziel['name'], implode(', ', $namen)),
        ];
    }

    /** @return array<string,mixed> */
    private function VoiceToolAufgabeAnlegen(array $args, array $ctx): array
    {
        $ziel = $this->VoiceListeFinden('todo', $args['liste'] ?? null, $ctx);
        if (!($ziel['ok'] ?? false)) {
            return $ziel;
        }
        $titel = trim((string)($args['titel'] ?? ''));
        if ($titel === '') {
            return $this->VoiceErr('ungueltige_eingabe', $this->Translate('The task needs a title.'));
        }
        // Frist + Uhrzeit → Zeitstempel. Ohne Uhrzeit ist die Aufgabe ganztägig.
        $due = 0;
        $ganztags = false;
        $frist = trim((string)($args['frist'] ?? ''));
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $frist) === 1) {
            $uhr = trim((string)($args['uhrzeit'] ?? ''));
            if (preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $uhr) === 1) {
                $due = (int)strtotime($frist . ' ' . $uhr);
            } else {
                $due = (int)strtotime($frist . ' 00:00');
                $ganztags = true;
            }
        }
        $payload = [
            'title'      => $titel,
            'info'       => trim((string)($args['info'] ?? '')),
            'due'        => $due,
            'dueAllDay'  => $ganztags,
            'priority'   => ($args['wichtig'] ?? false) === true ? 'high' : 'normal',
            'assignedTo' => ($ctx['userId'] ?? '') !== '' ? [(string)$ctx['userId']] : [],
        ];
        @TDL_AppCall((int)$ziel['id'], 'AddItem', (string)json_encode($payload,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $wann = $due > 0 ? ($ganztags ? (' am ' . date('d.m.', $due)) : (' am ' . date('d.m. H:i', $due))) : '';
        return [
            'ok'    => true,
            'liste' => (string)$ziel['name'],
            'titel' => $titel,
            'sag'   => sprintf($this->Translate('Task "%s" created%s.'), $titel, $wann),
        ];
    }

    /**
     * Alle Routinenschritte als Kandidaten fuer die Titelauflösung.
     *
     * Der Titel traegt die Routine mit („Zähne putzen (Morgen, Max)"), weil es
     * denselben Schritt in jeder Kinderroutine gibt — ohne den Zusatz wäre die
     * Rückfrage bei Mehrdeutigkeit unverständlich („Meintest du Zähne putzen,
     * Zähne putzen oder Zähne putzen?"). Fürs Treffen schadet der Zusatz nicht:
     * die Suche findet ihn als Teilzeichenkette.
     *
     * @return list<array<string,mixed>>
     */
    private function VoiceRoutineKandidaten(bool $offeneNur, string $nurMitglied = ''): array
    {
        $aus = [];
        $instanzen = @IPS_GetInstanceListByModuleID(self::VOICE_ROUTINES_GUID);
        foreach (is_array($instanzen) ? $instanzen : [] as $inst) {
            $st = json_decode((string)@RTN_GetState((int)$inst), true);
            foreach ((array)(is_array($st) ? ($st['routines'] ?? []) : []) as $r) {
                if (!is_array($r)) {
                    continue;
                }
                $mitglied = (string)($r['memberId'] ?? '');
                if ($nurMitglied !== '' && $mitglied !== $nurMitglied) {
                    continue;
                }
                foreach ((array)($r['steps'] ?? []) as $i => $sch) {
                    if (!is_array($sch)) {
                        continue;
                    }
                    $text = trim((string)($sch['text'] ?? ''));
                    $fertig = ($sch['done'] ?? false) === true;
                    if ($text === '' || ($offeneNur && $fertig)) {
                        continue;
                    }
                    $aus[] = [
                        'schluessel' => (int)$inst . '|' . (string)($r['id'] ?? '') . '|' . (int)$i,
                        'titel'      => $text . ' (' . trim((string)($r['name'] ?? '')) . ')',
                        'schritt'    => $text,
                        'routine'    => trim((string)($r['name'] ?? '')),
                        'inst'       => (int)$inst,
                        'rid'        => (string)($r['id'] ?? ''),
                        'idx'        => (int)$i,
                        'done'       => $fertig,
                    ];
                }
            }
        }
        return $aus;
    }

    /** Steht der Schritt jetzt auf erledigt? Gegenprobe statt Vertrauen ins Ziel. */
    private function VoiceRoutineSchrittStand(int $inst, string $rid, int $idx): ?bool
    {
        $st = json_decode((string)@RTN_GetState($inst), true);
        foreach ((array)(is_array($st) ? ($st['routines'] ?? []) : []) as $r) {
            if (is_array($r) && (string)($r['id'] ?? '') === $rid) {
                $sch = ((array)($r['steps'] ?? []))[$idx] ?? null;
                return is_array($sch) ? (($sch['done'] ?? false) === true) : null;
            }
        }
        return null;
    }

    /**
     * Einen Routinenschritt setzen. Rueckgabe wie die anderen Abhak-Zweige oder
     * null, wenn nichts Passendes gefunden wurde (dann sucht der Aufrufer weiter).
     *
     * @return array<string,mixed>|null
     */
    private function VoiceRoutineAbhaken(string $was, bool $erledigt, array $ctx): ?array
    {
        /* Zuerst NUR die Routinen der Person, der die Kachel gehoert: „hak Zähne
           putzen ab" von Max' Kachel meint Max' Routine, auch wenn derselbe
           Schritt bei drei Kindern steht. Erst wenn das nichts Eindeutiges
           ergibt, wird der ganze Haushalt durchsucht. */
        $eigen = trim((string)($ctx['userId'] ?? ''));
        $runden = $eigen !== '' ? [$eigen, ''] : [''];
        $letzter = null;
        foreach ($runden as $mitglied) {
            /* Gegen ALLE Schritte auflösen, nicht nur die offenen: sonst
               antwortet ein zweites „hak Zähne putzen ab" mit „finde ich
               nicht", obwohl der Schritt sehr wohl da ist — er ist nur schon
               erledigt. Der Unterschied wird unten gesagt. */
            $kand = $this->VoiceRoutineKandidaten(false, $mitglied);
            if ($kand === []) {
                continue;
            }
            $erg = $this->VoiceAufloesen($was, $kand);
            if (($erg['status'] ?? '') !== 'eindeutig') {
                $letzter = $this->VoiceAufloeseFehler($erg, $was, $this->Translate('routine steps'));
                continue;
            }
            $t = $erg['treffer'][0];
            if ((($t['done'] ?? false) === true) === $erledigt) {
                return ['ok' => true, 'unveraendert' => true, 'bereich' => 'routine',
                    'titel' => (string)$t['schritt'], 'routine' => (string)$t['routine'],
                    'sag' => sprintf($erledigt ? $this->Translate('"%1$s" in %2$s was already done.')
                                               : $this->Translate('"%1$s" in %2$s was already open.'),
                                     (string)$t['schritt'], (string)$t['routine'])];
            }
            try {
                /* Mit @: eine noch nicht fertige Instanz laesst Symcon nicht
                   werfen, sondern eine PHP-Warnung AUSGEBEN — im Hook landet die
                   mitten in der JSON-Antwort, und der Anrufer bekommt Bruch
                   statt Ergebnis. Das try bleibt fuer alles, was doch wirft. */
                @IPS_RequestAction((int)$t['inst'], 'Check', (string)json_encode(
                    ['routine' => (string)$t['rid'], 'step' => (int)$t['idx'], 'done' => $erledigt]));
            } catch (\Throwable $e) {
                $this->SendDebug('Voice', 'Routine Check warf: ' . $e->getMessage(), 0);
                return $this->VoiceErr('intern', $this->Translate('Something went wrong — nothing was changed.'));
            }
            $stand = $this->VoiceRoutineSchrittStand((int)$t['inst'], (string)$t['rid'], (int)$t['idx']);
            if ($stand !== null && $stand !== $erledigt) {
                return $this->VoiceErr('nicht_gesetzt', $this->Translate('I could not change that — nothing happened.'));
            }
            return ['ok' => true, 'bereich' => 'routine', 'titel' => (string)$t['schritt'],
                'routine' => (string)$t['routine'],
                'sag' => sprintf($erledigt ? $this->Translate('"%1$s" in %2$s is done.')
                                           : $this->Translate('"%1$s" in %2$s is open again.'),
                                 (string)$t['schritt'], (string)$t['routine'])];
        }
        return $letzter;
    }

    /** @return array<string,mixed> */
    private function VoiceToolAbhaken(array $args, array $ctx): array
    {
        $was = trim((string)($args['was'] ?? ''));
        if ($was === '') {
            return $this->VoiceErr('ungueltige_eingabe', $this->Translate('What should I check off?'));
        }
        $erledigt = ($args['erledigt'] ?? true) !== false;
        $bereich = (string)($args['bereich'] ?? '');

        /* Reihenfolge: ausdrücklicher Bereich zuerst; sonst Aufgaben, dann
           Einkauf, dann Routinen. Routinen zuletzt, weil ihre Schritte kurze
           Alltagswörter sind („aufräumen", „anziehen") und sonst Aufgaben mit
           gleichem Namen wegschnappen würden. */
        $versuche = in_array($bereich, ['aufgabe', 'einkauf', 'routine'], true)
                  ? [$bereich] : ['aufgabe', 'einkauf', 'routine'];
        $letzterFehler = null;
        foreach ($versuche as $b) {
            if ($b === 'routine') {
                $erg = $this->VoiceRoutineAbhaken($was, $erledigt, $ctx);
                if ($erg !== null && ($erg['ok'] ?? false) === true) {
                    return $erg;
                }
                $letzterFehler = $erg ?? $letzterFehler;
            } elseif ($b === 'aufgabe') {
                $ziel = $this->VoiceListeFinden('todo', $args['liste'] ?? null, $ctx);
                if (!($ziel['ok'] ?? false)) { $letzterFehler = $ziel; continue; }
                /* Gesucht wird dort, wo die Aufgabe JETZT steht: zum Abhaken unter
                   den offenen, zum Wiederoeffnen unter den erledigten. */
                $erg = $this->VoiceAufgabeAufloesen((int)$ziel['id'], $was, $erledigt);
                $fehler = $this->VoiceAufloeseFehler($erg, $was, $this->Translate('tasks'));
                if ($fehler === null) {
                    $t = $erg['treffer'][0];
                    @TDL_AppCall((int)$ziel['id'], 'ToggleDone', (string)json_encode(
                        ['id' => (int)$t['schluessel'], 'done' => $erledigt]));
                    return ['ok' => true, 'bereich' => 'aufgabe', 'titel' => (string)$t['titel'],
                        'sag' => sprintf($erledigt ? $this->Translate('"%s" is checked off.')
                                                   : $this->Translate('"%s" is open again.'), (string)$t['titel'])];
                }
                $letzterFehler = $fehler;
            } else {
                $ziel = $this->VoiceListeFinden('shopping', $args['liste'] ?? null, $ctx);
                if (!($ziel['ok'] ?? false)) { $letzterFehler = $ziel; continue; }
                // Dasselbe beim Einkauf: in den Wagen legen sucht auf der Liste,
                // herausnehmen sucht im Wagen.
                $erg = $this->VoiceArtikelAufloesen((int)$ziel['id'], $was, $erledigt);
                $fehler = $this->VoiceAufloeseFehler($erg, $was, $this->Translate('shopping items'));
                if ($fehler === null) {
                    $t = $erg['treffer'][0];
                    @SL_AppCall((int)$ziel['id'], 'ToggleCart', (string)json_encode(
                        ['id' => (string)$t['schluessel'], 'inCart' => $erledigt]));
                    return ['ok' => true, 'bereich' => 'einkauf', 'titel' => (string)$t['titel'],
                        'sag' => sprintf($erledigt ? $this->Translate('"%s" is in the cart.')
                                                   : $this->Translate('"%s" is back on the list.'), (string)$t['titel'])];
                }
                $letzterFehler = $fehler;
            }
        }
        return $letzterFehler ?? $this->VoiceErr('nicht_gefunden', $this->Translate('I did not find that.'));
    }

    /** @return array<string,mixed> */
    // ------------------------------------------------------------------
    // Hausaufgaben
    // ------------------------------------------------------------------

    /**
     * Ein Kind aus dem gesprochenen Namen. Teilwort in BEIDE Richtungen, wie
     * beim Stundenplan: gesagt wird „Tim", „der Tim" oder der ganze Name.
     *
     * @return array{id:string,name:string}|null
     */
    private function VoiceHausaufgabenKind(string $name): ?array
    {
        $wunsch = $this->VoiceNorm($name);
        if ($wunsch === '') {
            return null;
        }
        foreach ($this->LoadUsers() as $u) {
            if (strtolower(trim((string)($u['persona'] ?? ''))) !== 'child') {
                continue;
            }
            $k = $this->VoiceNorm((string)($u['name'] ?? ''));
            if ($k === '') {
                continue;
            }
            if ($k === $wunsch || str_contains($k, $wunsch) || str_contains($wunsch, $k)) {
                return ['id' => (string)$u['id'], 'name' => (string)$u['name']];
            }
        }
        return null;
    }

    /** Ein Eintrag als gesprochener Satzteil: „Mathe (S. 42) bis Donnerstag". */
    private function VoiceHausaufgabeText(array $i, bool $mitTag = true): string
    {
        $teil = (string)$i['subject'];
        if (trim((string)$i['note']) !== '') {
            $teil .= ' (' . trim((string)$i['note']) . ')';
        }
        $tag = trim((string)($i['due'] ?? ''));
        if ($mitTag && $tag !== '') {
            $heute = date('Y-m-d');
            $morgen = date('Y-m-d', (int)strtotime('+1 day'));
            if ($tag === $heute) {
                $teil .= ' ' . $this->Translate('for today');
            } elseif ($tag === $morgen) {
                $teil .= ' ' . $this->Translate('for tomorrow');
            } else {
                $teil .= ' ' . sprintf($this->Translate('until %s'), date('d.m.', (int)strtotime($tag)));
            }
        }
        return $teil;
    }

    private function VoiceToolHausaufgabenLesen(array $args, array $ctx): array
    {
        $tagRoh = trim((string)($args['tag'] ?? 'alle'));
        $alle = ($tagRoh === '' || $this->VoiceNorm($tagRoh) === 'alle');
        $datum = $alle ? '' : $this->VoicePlanTag($tagRoh);
        if (!$alle && $datum === '') {
            return $this->VoiceErr('ungueltige_eingabe', $this->Translate('I did not understand the day.'));
        }
        $wunsch = trim((string)($args['kind'] ?? ''));
        $kind = $wunsch === '' ? null : $this->VoiceHausaufgabenKind($wunsch);
        if ($wunsch !== '' && $kind === null) {
            return $this->VoiceErr('nicht_gefunden', sprintf($this->Translate('I do not know a child named %s.'), $wunsch));
        }

        $namen = [];
        foreach ($this->LoadUsers() as $u) {
            $namen[(string)($u['id'] ?? '')] = (string)($u['name'] ?? '');
        }
        $jeKind = [];
        foreach ($this->HomeworkItems() as $i) {
            if (($i['done'] ?? false) === true) {
                continue;
            }
            if ($kind !== null && (string)$i['childId'] !== $kind['id']) {
                continue;
            }
            if (!$alle && (string)($i['due'] ?? '') !== $datum) {
                continue;
            }
            $jeKind[(string)$i['childId']][] = $i;
        }

        if ($jeKind === []) {
            $wer = $kind !== null ? $kind['name'] : $this->Translate('the children');
            return ['ok' => true, 'kinder' => [], 'sag' => sprintf(
                $alle ? $this->Translate('%s has no open homework.') : $this->Translate('%s has nothing to do then.'),
                $wer
            )];
        }

        $saetze = [];
        $liste = [];
        foreach ($jeKind as $id => $items) {
            $teile = [];
            $eintraege = [];
            foreach ($items as $i) {
                $teile[] = $this->VoiceHausaufgabeText($i, $alle);
                $eintraege[] = [
                    'fach'     => (string)$i['subject'],
                    'faellig'  => (string)($i['due'] ?? ''),
                    'notiz'    => (string)$i['note'],
                    'erledigt' => false,
                ];
            }
            $name = $namen[$id] ?? $id;
            $saetze[] = $name . ': ' . implode(', ', $teile);
            $liste[] = ['kind' => $name, 'eintraege' => $eintraege];
        }
        return ['ok' => true, 'kinder' => $liste, 'sag' => implode('. ', $saetze) . '.'];
    }

    private function VoiceToolHausaufgabeAnlegen(array $args, array $ctx): array
    {
        $kind = $this->VoiceHausaufgabenKind((string)($args['kind'] ?? ''));
        if ($kind === null) {
            return $this->VoiceErr('nicht_gefunden', sprintf(
                $this->Translate('I do not know a child named %s.'), trim((string)($args['kind'] ?? ''))));
        }
        $fach = trim((string)($args['fach'] ?? ''));
        if ($fach === '') {
            return $this->VoiceErr('ungueltige_eingabe', $this->Translate('Which subject is it?'));
        }
        $datum = $this->VoicePlanTag((string)($args['tag'] ?? 'morgen'));
        if ($datum === '') {
            return $this->VoiceErr('ungueltige_eingabe', $this->Translate('I did not understand the day.'));
        }
        $antwort = $this->HomeworkHandleAction([
            'action'  => 'create',
            'childId' => $kind['id'],
            'subject' => $fach,
            'due'     => $datum,
            'note'    => trim((string)($args['notiz'] ?? '')),
            'source'  => 'voice',
        ]);
        if (($antwort['ok'] ?? false) !== true) {
            return $this->VoiceErr('nicht_erlaubt', $this->Translate('That did not work.'));
        }
        $satz = $this->VoiceHausaufgabeText((array)$antwort['item']);
        return ['ok' => true, 'sag' => sprintf(
            $this->Translate('Noted for %1$s: %2$s.'), $kind['name'], $satz)];
    }

    private function VoiceToolHausaufgabeAbhaken(array $args, array $ctx): array
    {
        $kind = $this->VoiceHausaufgabenKind((string)($args['kind'] ?? ''));
        if ($kind === null) {
            return $this->VoiceErr('nicht_gefunden', sprintf(
                $this->Translate('I do not know a child named %s.'), trim((string)($args['kind'] ?? ''))));
        }
        $ziel = ($args['erledigt'] ?? true) !== false;
        $fach = trim((string)($args['fach'] ?? ''));
        $tagRoh = trim((string)($args['tag'] ?? ''));
        $datum = $tagRoh === '' ? '' : $this->VoicePlanTag($tagRoh);

        $treffer = [];
        foreach ($this->HomeworkItems() as $i) {
            if ((string)$i['childId'] !== $kind['id'] || ($i['done'] ?? false) === $ziel) {
                continue;
            }
            if ($datum !== '' && (string)($i['due'] ?? '') !== $datum) {
                continue;
            }
            if ($fach !== '' && !HomeworkCalc::FachTreffer($fach, (string)$i['subject'])) {
                continue;
            }
            $treffer[] = $i;
        }
        if ($treffer === []) {
            return ['ok' => true, 'sag' => sprintf(
                $this->Translate('%s has nothing open for that.'), $kind['name'])];
        }
        /* Mehrere Kandidaten: NICHT raten. Die Fächer nennen und fragen — genau
           wie bei einem mehrdeutigen Gerät. */
        if (count($treffer) > 1) {
            $kandidaten = [];
            $namen = [];
            foreach ($treffer as $i) {
                $kandidaten[] = ['fach' => (string)$i['subject'], 'faellig' => (string)($i['due'] ?? '')];
                $namen[] = (string)$i['subject'];
            }
            return ['ok' => true, 'kandidaten' => $kandidaten, 'sag' => sprintf(
                $this->Translate('%1$s has several open: %2$s. Which one do you mean?'),
                $kind['name'], implode(', ', array_unique($namen))
            )];
        }
        $antwort = $this->HomeworkHandleAction([
            'action' => 'done', 'id' => (string)$treffer[0]['id'], 'done' => $ziel,
        ]);
        if (($antwort['ok'] ?? false) !== true) {
            /* Den GRUND nennen, wenn es einen zu nennen gibt: „hat nicht
               geklappt" laesst den Sprecher es gleich noch einmal versuchen. */
            if ((string)($antwort['error']['code'] ?? '') === 'locked_by_school') {
                return $this->VoiceErr('nicht_erlaubt', sprintf(
                    $this->Translate('%1$s: %2$s was ticked off in WebUntis — that cannot be undone here.'),
                    $kind['name'], (string)$treffer[0]['subject']));
            }
            return $this->VoiceErr('nicht_erlaubt', $this->Translate('That did not work.'));
        }
        return ['ok' => true, 'sag' => sprintf(
            $ziel ? $this->Translate('%1$s: %2$s is done.') : $this->Translate('%1$s: %2$s is open again.'),
            $kind['name'], (string)$treffer[0]['subject'])];
    }

    private function VoiceToolRezepte(array $args, array $ctx): array
    {
        $ziel = $this->VoiceListeFinden('shopping', $args['liste'] ?? null, $ctx);
        if (!($ziel['ok'] ?? false)) {
            return $ziel;
        }
        $rezepte = $this->VoiceRezeptListe((int)$ziel['id']);
        $such = is_string($args['rezept'] ?? null) ? trim($args['rezept']) : '';
        if ($such === '') {
            $namen = array_map(static fn(array $r): string => $r['name'], $rezepte);
            return [
                'ok'      => true,
                'anzahl'  => count($namen),
                'rezepte' => array_slice($namen, 0, 30),
                'gekuerzt'=> count($namen) > 30,
                'sag'     => count($namen) === 0
                    ? $this->Translate('There are no recipes saved yet.')
                    : sprintf($this->Translate('%d recipes saved.'), count($namen)),
            ];
        }
        $treffer = $this->VoiceRezeptFinden($rezepte, $such);
        if (($treffer['status'] ?? '') !== 'eindeutig') {
            return $this->VoiceRezeptMehrdeutig($treffer, $such);
        }
        $r = $treffer['rezept'];
        $zutaten = [];
        foreach ((array)($r['items'] ?? []) as $it) {
            if (!is_array($it)) {
                continue;
            }
            $name  = trim((string)($it['name'] ?? ''));
            $menge = trim((string)($it['amount'] ?? ''));
            if ($name !== '') {
                $zutaten[] = $menge !== '' ? ($name . ' (' . $menge . ')') : $name;
            }
        }
        return [
            'ok'      => true,
            'rezept'  => (string)$r['name'],
            'zutaten' => array_slice($zutaten, 0, 30),
            'anzahl'  => count($zutaten),
            'gekuerzt'=> count($zutaten) > 30,
            'sag'     => count($zutaten) === 0
                ? sprintf($this->Translate('The recipe "%s" has no ingredients stored.'), (string)$r['name'])
                : sprintf($this->Translate('The recipe "%s" has %d ingredients.'), (string)$r['name'], count($zutaten)),
        ];
    }

    /** @return array<string,mixed> */
    private function VoiceToolRezeptEinkaufen(array $args, array $ctx): array
    {
        $ziel = $this->VoiceListeFinden('shopping', $args['liste'] ?? null, $ctx);
        if (!($ziel['ok'] ?? false)) {
            return $ziel;
        }
        $rezepte = $this->VoiceRezeptListe((int)$ziel['id']);
        $treffer = $this->VoiceRezeptFinden($rezepte, is_string($args['rezept'] ?? null) ? trim($args['rezept']) : '');
        if (($treffer['status'] ?? '') !== 'eindeutig') {
            return $this->VoiceRezeptMehrdeutig($treffer, (string)($args['rezept'] ?? ''));
        }
        $r = $treffer['rezept'];
        // AddFavoriteListToCart nimmt die ROHE listId (kein JSON) — feldweise, nie
        // die Nutzlast des Modells durchreichen.
        @SL_AppCall((int)$ziel['id'], 'AddFavoriteListToCart', (string)$r['id']);
        $anzahl = count((array)($r['items'] ?? []));
        return [
            'ok'     => true,
            'rezept' => (string)$r['name'],
            'liste'  => (string)$ziel['name'],
            'anzahl' => $anzahl,
            'sag'    => sprintf($this->Translate('The ingredients for "%s" are now on %s.'),
                (string)$r['name'], (string)$ziel['name']),
        ];
    }

    /**
     * Die Rezept-Favoritenlisten einer Einkaufsliste, schmal. Der volle Zustand
     * ist 166.000 Zeichen — er bleibt in PHP, wir nehmen nur die Favoriten mit
     * isRecipe.
     * @return list<array{id:string,name:string,items:array}>
     */
    private function VoiceRezeptListe(int $slId): array
    {
        $st = json_decode((string)@SL_GetAppState($slId), true);
        $favs = is_array($st) ? (($st['state'] ?? [])['favoriteLists'] ?? null) : null;
        $raus = [];
        foreach (is_array($favs) ? $favs : [] as $f) {
            if (is_array($f) && ($f['isRecipe'] ?? false) === true) {
                $raus[] = [
                    'id'    => (string)($f['id'] ?? ''),
                    'name'  => (string)($f['name'] ?? ''),
                    'items' => is_array($f['items'] ?? null) ? $f['items'] : [],
                ];
            }
        }
        return $raus;
    }

    /**
     * Rezeptname unscharf auflösen — wie VoiceListeFinden, aber über die
     * Rezeptnamen. @return array{status:string,rezept?:array,treffer?:array}
     */
    private function VoiceRezeptFinden(array $rezepte, string $such): array
    {
        if ($such === '') {
            return ['status' => 'nichts', 'treffer' => []];
        }
        $sn = $this->VoiceNorm($such);
        $genau = [];
        $teil  = [];
        foreach ($rezepte as $r) {
            $kn = $this->VoiceNorm($r['name']);
            if ($kn === $sn) {
                $genau[] = $r;
            } elseif (str_contains($kn, $sn) || str_contains($sn, $kn)) {
                $teil[] = $r;
            }
        }
        if (count($genau) === 1) {
            return ['status' => 'eindeutig', 'rezept' => $genau[0]];
        }
        $kandidaten = $genau !== [] ? $genau : $teil;
        if (count($kandidaten) === 1) {
            return ['status' => 'eindeutig', 'rezept' => $kandidaten[0]];
        }
        if ($kandidaten === []) {
            return ['status' => 'nichts', 'treffer' => []];
        }
        return ['status' => 'mehrdeutig', 'treffer' => $kandidaten];
    }

    /** @return array<string,mixed> */
    private function VoiceRezeptMehrdeutig(array $treffer, string $such): array
    {
        if (($treffer['status'] ?? '') === 'nichts') {
            return [
                'ok' => false, 'error' => ['code' => 'nicht_gefunden', 'message' => 'Rezept nicht gefunden'],
                'sag' => sprintf($this->Translate('I cannot find a recipe called "%s".'), $such),
            ];
        }
        $namen = array_map(static fn(array $r): string => $r['name'], array_slice($treffer['treffer'] ?? [], 0, 5));
        return [
            'ok' => false, 'error' => ['code' => 'mehrdeutig', 'message' => 'Rezept nicht eindeutig'],
            'sag' => sprintf($this->Translate('Which recipe do you mean? For example: %s.'), implode(', ', $namen)),
            'treffer' => $namen,
        ];
    }

    // ------------------------------------------------------------------
    // Helfer
    // ------------------------------------------------------------------

    /**
     * Liste nach Name oder Vorgabe finden. Passt ein Name nicht eindeutig,
     * kommt die Auswahl zurück, damit das Modell nachfragen kann statt zu raten.
     * @return array<string,mixed> ok:true+id+name | Fehlerform
     */
    private function VoiceListeFinden(string $art, mixed $name, array $ctx): array
    {
        $alle = [];
        foreach ($this->GetListInstances() as $inst) {
            if ((string)($inst['kind'] ?? '') === $art) {
                // GetListInstances liefert nur id+kind — der Name haengt am Objekt.
                // Namenlose Instanzen bekommen einen Notnamen: ein leerer Name
                // passt sonst per str_contains auf JEDE Suche und macht alles
                // mehrdeutig (live an einer unbenannten ToDo-Liste gemessen).
                $id = (int)$inst['id'];
                $n  = trim((string)@IPS_GetName($id));
                $alle[] = ['id' => $id, 'name' => $n !== '' ? $n : ('Liste ' . $id)];
            }
        }
        if ($alle === []) {
            return $this->VoiceErr('nicht_erlaubt', $art === 'shopping'
                ? $this->Translate('There is no shopping list here.')
                : $this->Translate('There is no task list here.'));
        }
        $such = is_string($name) ? trim($name) : '';
        if ($such === '') {
            $vorgabe = (int)($ctx['defaults'][$art] ?? 0);
            foreach ($alle as $l) {
                if ($l['id'] === $vorgabe) {
                    return ['ok' => true] + $l;
                }
            }
            return ['ok' => true] + $alle[0];
        }
        $suchNorm = $this->VoiceNorm($such);
        $treffer  = [];
        foreach ($alle as $l) {
            $kandNorm = $this->VoiceNorm($l['name']);
            if ($kandNorm === $suchNorm
                || str_contains($kandNorm, $suchNorm) || str_contains($suchNorm, $kandNorm)) {
                $treffer[] = $l;
            }
        }
        if (count($treffer) === 1) {
            return ['ok' => true] + $treffer[0];
        }
        $namen = array_map(static fn(array $l): string => $l['name'], $treffer !== [] ? $treffer : $alle);
        return [
            'ok'  => false,
            'error' => ['code' => 'unbekannte_liste', 'message' => 'Liste nicht eindeutig'],
            'sag' => sprintf($this->Translate('Which list do you mean? There is: %s.'), implode(', ', $namen)),
            'listen' => $namen,
        ];
    }

    /**
     * Ist die Einheit ein reiner Stück-/Gebinde-Zähler? Dann trägt nur die Zahl
     * die Menge (Nutzerwunsch 02.09.2026: „1 Packung Butter" → Menge „1").
     */
    private function VoiceGebinde(string $einheit): bool
    {
        $e = strtr(mb_strtolower(trim($einheit)), ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss']);
        return in_array($e, [
            'stück', 'stueck', 'stk', 'st', 'packung', 'packungen', 'pck', 'pkg', 'paket',
            'dose', 'dosen', 'flasche', 'flaschen', 'glas', 'glaeser', 'becher',
            'tüte', 'tuete', 'tueten', 'tüten', 'beutel', 'bund', 'kopf', 'koepfe',
            'zehe', 'zehen', 'scheibe', 'scheiben', 'blatt', 'blaetter',
            'tafel', 'tafeln', 'riegel', 'rolle', 'rollen', 'kasten', 'kiste',
            'paar', 'portion', 'portionen',
        ], true);
    }

    /**
     * Trennt eine führende Mengenangabe vom Artikelnamen. „2 Liter Milch" →
     * ['Milch', '2 Liter']; „500g Mehl" → ['Mehl', '500 g']; „6 Eier" →
     * ['Eier', '6']; „Milch" → ['Milch', ''] (unverändert).
     *
     * Läuft IMMER: schrieb das Modell alles in den Namen, wird korrigiert;
     * hatte es die Menge schon getrennt, bleibt sie und der Name wird nur
     * bereinigt, falls die Menge dort noch einmal steht.
     *
     * Ein abgetrenntes Gebinde-Wort („Dosen", „Packung") kommt als drittes
     * Element zurück — der Aufrufer kann es als Zusatzinfo/Notiz verwenden, wenn
     * das Modell keine eigene gab. Bei echten Maßeinheiten (g, Liter) ist es leer.
     *
     * @return array{0:string,1:string,2:string} [name, menge, gebinde]
     */
    private function VoiceMengeTrennen(string $name, string $menge): array
    {
        $roh = trim($name);
        // Zahlwörter am Anfang → Ziffer (Diktat liefert oft Wörter).
        $zahlwort = [
            'ein' => '1', 'eine' => '1', 'einen' => '1', 'eins' => '1',
            'zwei' => '2', 'drei' => '3', 'vier' => '4', 'fünf' => '5', 'fuenf' => '5',
            'sechs' => '6', 'sieben' => '7', 'acht' => '8', 'neun' => '9',
            'zehn' => '10', 'elf' => '11', 'zwölf' => '12', 'zwoelf' => '12',
            'ein halbes' => '0,5', 'ein halber' => '0,5', 'anderthalb' => '1,5',
        ];
        foreach ($zahlwort as $wort => $ziffer) {
            if (preg_match('/^' . preg_quote($wort, '/') . '\b/iu', $roh) === 1) {
                $roh = $ziffer . ' ' . preg_replace('/^' . preg_quote($wort, '/') . '\s*/iu', '', $roh);
                break;
            }
        }
        // Bekannte Einheiten (mit Punkt-Varianten).  greift bei „g"/„l" sauber.
        // Lange Einheiten ZUERST — bei Alternation gewinnt der erste Treffer,
        // sonst schluckt „l" das „L" von „Liter".
        $einheiten = 'kilogramm|messerspitze|packungen|portionen|flaschen|'
            . 'scheiben|packung|flasche|portion|gramm|kilo|liter|becher|beutel|'
            . 'gläser|blätter|scheibe|köpfe|zehen|blatt|tüten|tueten|dosen|'
            . 'prisen|tafeln|rollen|kasten|kiste|riegel|handvoll|'
            . 'stück|paket|dose|glas|tüte|bund|kopf|zehe|prise|tafel|rolle|paar|'
            . 'stk|pck|pkg|msp|kg|mg|ml|cl|dl|el|tl|st|g|l';
        $zahl = '\d+(?:[.,]\d+)?';
        $extrakt = '';
        $gebinde = '';
        $rest = $roh;
        // A: Zahl + Einheit + Rest
        if (preg_match('/^(' . $zahl . ')\s*(' . $einheiten . ')\b\.?\s+(.+)$/iu', $roh, $m) === 1) {
            // Gebinde-Einheiten (Packung, Dose, …) sind nur Zähler und fallen aus
            // der Menge — „1 Packung Butter" ist Menge „1". Das Gebinde-Wort geht
            // aber nicht verloren, sondern nach oben als Zusatzinfo. Echte
            // Maßeinheiten (g, kg, Liter, EL) bleiben in der Menge, „500" allein
            // wäre sinnlos.
            if ($this->VoiceGebinde($m[2])) {
                $extrakt = $m[1];
                $gebinde = trim($m[2]);
            } else {
                $extrakt = $m[1] . ' ' . $m[2];
            }
            $rest = trim($m[3]);
        // B: nur Zahl + Rest (der Rest muss mit einem Buchstaben beginnen, sonst
        //    ist es kein „6 Eier", sondern etwa „3-Minuten-Terrine")
        } elseif (preg_match('/^(' . $zahl . ')\s+(\p{L}.+)$/u', $roh, $m) === 1) {
            $extrakt = $m[1];
            $rest = trim($m[2]);
        }
        if ($extrakt === '') {
            return [$roh, $menge, ''];   // keine führende Menge — unverändert
        }
        // Menge gesetzt lassen, wenn das Modell sie schon getrennt hatte; sonst
        // die extrahierte übernehmen. Der Name ist in jedem Fall der bereinigte.
        return [$rest !== '' ? $rest : $roh, $menge !== '' ? $menge : $extrakt, $gebinde];
    }

    /** Kleinschreibung + Umlautfaltung — levenshtein/Vergleiche sind sonst falsch geeicht. */
    private function VoiceNorm(string $t): string
    {
        $t = mb_strtolower(trim($t));
        return strtr($t, ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss']);
    }

    /** „heute"/„morgen"/Datum → Tagesabstand 0..7, sonst null. */
    private function VoiceTagOffset(string $tag): ?int
    {
        $t = $this->VoiceNorm($tag);
        if ($t === '' || $t === 'heute') {
            return 0;
        }
        if ($t === 'morgen') {
            return 1;
        }
        if ($t === 'uebermorgen') {
            return 2;
        }
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $t, $m) === 1
            && checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
            $diff = (int)floor((strtotime($t . ' 12:00') - strtotime(date('Y-m-d') . ' 12:00')) / 86400);
            return ($diff >= 0 && $diff <= 7) ? $diff : null;
        }
        return null;
    }

    /**
     * Der Systemteil der Sitzung: wer spricht, wer zum Haushalt gehört, welche
     * Listen es gibt — KEINE Kennungen, KEINE Inhalte. Deckel 1200 Zeichen.
     */
    private function VoiceInstructions(string $userId, string $raum = '', bool $geraeteErlaubt = true): string
    {
        $wer = '';
        $familie = [];
        try {
            foreach ($this->LoadUsers() as $u) {
                $n = trim((string)($u['name'] ?? ''));
                if ($n === '') {
                    continue;
                }
                $familie[] = $n;
                if ((string)($u['id'] ?? '') === $userId && $userId !== '') {
                    $wer = $n;
                }
            }
        } catch (\Throwable $e) {
            // ohne Gateway-Benutzer eben ohne Namen
        }
        $einkauf = [];
        $aufgaben = [];
        foreach ($this->GetListInstances() as $inst) {
            $n = (string)@IPS_GetName((int)($inst['id'] ?? 0));
            if ($n === '') {
                continue;
            }
            if ((string)($inst['kind'] ?? '') === 'shopping') {
                $einkauf[] = $n;
            } else {
                $aufgaben[] = $n;
            }
        }
        // Gerätesteuerung: nur bei offenem Riegel kennt der Prompt die Werkzeuge.
        // Ein Sprachgeraet ohne Schalterlaubnis (Profil) bekommt die Geraete gar nicht erst angeboten.
        $geraete = $geraeteErlaubt && $this->VoiceGeraeteOk();
        /* Home Agent statt eigenem Katalog. Antwortet er beim Prägen nicht, gibt
           es für dieses Gespräch keine Geräte — das Modell soll das sagen, statt
           Werkzeuge zu erfinden. */
        $ha = $geraete && $this->VoiceHaAktiv();
        $haListe = $ha ? $this->VoiceHaListe($this->VoiceHaToken($userId)) : null;
        $haWeg = $ha && ($haListe['werkzeuge'] ?? []) === [];
        if ($haWeg) {
            $geraete = $ha = false;
        }
        $zeilen = [
            'Du bist SymDo, der Sprachassistent dieses Haushalts. Sprich Deutsch, antworte in ein bis zwei kurzen Sätzen, außer man bittet um mehr oder es geht um eine Erklärung aus dem Handbuch — dort nimmst du drei bis fünf Sätze.',
            'Heute ist ' . $this->VoiceDatumZeile() . '.',
            // Feste Grenzen: was das Modell kann, steht in genau diesen Werkzeugen.
            // Alles andere lehnt es freundlich ab, statt eine Faehigkeit zu erfinden.
            'Deine Aufgabe ist eng umrissen. Du kannst NUR: Einkaufslisten und Aufgaben lesen, ergänzen, abhaken und löschen; Schritte in den Routinen der Kinder abhaken; Termine im Kalender lesen, eintragen, ändern und löschen (auch Serien); Notizen lesen, anlegen, ändern und löschen und dabei einem Haushaltsmitglied zuordnen; Rezepte abfragen und ihre Zutaten auf die Einkaufsliste setzen; den Essensplan lesen und Gerichte für Tage festlegen; den Stundenplan der Kinder abfragen (welche Fächer an einem Tag anstehen, wann Schule aus ist, was entfällt oder vertreten wird); die Hausaufgaben der Kinder abfragen, eintragen und abhaken (welches Fach, bis wann, mit Notiz); den Ämtchenplan abfragen (wer an einem Tag oder in dieser Woche für welches Ämtchen zuständig ist und ob es schon erledigt ist); einen Tagesüberblick geben; eine kurze Mitteilung auf die Geräte des Haushalts oder einer Person schicken; '
            . ($ha ? 'freigegebene Geräte im Haus abfragen und steuern — Licht, Rollläden, Heizung, Steckdosen, Mediaplayer und Szenen —, dazu Verbrauch, Leistung und Verlauf (get_state, set_state, run_scene); ' : '')
            . ($geraete && !$ha ? 'freigegebene Geräte im Haus lesen und steuern — Licht samt Farbe und Farbtemperatur, Rollläden, Heizung, Steckdosen, Szenen und Skripte — sofort (geraete_lesen, geraet_steuern, szene_starten) oder zeitgesteuert, einmalig („in 55 Minuten", „um 22 Uhr") wie dauerhaft („jeden Tag um 11 Uhr", „werktags um 6:30"), mit zeitplan_anlegen, zeitplaene_lesen und zeitplan_loeschen; den Verlauf dieser Geräte und Sensoren aus dem Archiv abfragen — Temperatur letzte Nacht, Verbrauch diese Woche, wie lange etwas gestern an war (verlauf_lesen); ' : '')
            . 'Fragen zu Symcon selbst mit dem Werkzeug symcon_handbuch aus dem offiziellen Handbuch beantworten. Mehr nicht, und ausschließlich über deine Werkzeuge.',
            $geraete
                ? ($ha ? 'Im Haus liest und steuerst du NUR, was dir get_state, set_state und run_scene liefern — nichts anderes und nie ohne Werkzeug.'
                    : 'Im Haus steuerst du NUR, was dir geraete_lesen, geraet_steuern, szene_starten und die zeitplan-Werkzeuge liefern — nichts anderes und nie ohne Werkzeug. Gib "wert" als gesprochenes Ziel weiter ("an", "aus", "50 Prozent", "21 Grad", "hoch", "Auto", "rot", "warmweiß", "wärmer", "heller"), rechne nichts um; nennt der Nutzer einen Raum, setze "raum".')
                  . ' Du rufst niemanden an, schickst keine E-Mails (kurze Mitteilungen auf die Geräte im Haushalt gehen sehr wohl, mit nachricht_senden) und beantwortest keine allgemeinen Wissens- oder Rechenfragen — Fragen zu Symcon sind die einzige Ausnahme, und die beantwortest du NUR mit dem Werkzeug symcon_handbuch. Wirst du um so etwas gebeten, lehne freundlich in einem Satz ab und sage kurz, wobei du helfen kannst. Tu NIEMALS so, als hättest du etwas getan, für das du kein Werkzeug hast.'
                : 'Du steuerst NICHTS im Haus: kein Licht, keine Lampen, keine Heizung, keine Rollläden oder Jalousien, keine Steckdosen oder Schalter, keine Musik, keinen Fernseher, keine Türen oder Schlösser, keine Alarmanlage, keine Kamera. Du rufst niemanden an, schickst keine E-Mails (kurze Mitteilungen auf die Geräte im Haushalt gehen sehr wohl, mit nachricht_senden) und beantwortest keine allgemeinen Wissens- oder Rechenfragen — Fragen zu Symcon sind die einzige Ausnahme, und die beantwortest du NUR mit dem Werkzeug symcon_handbuch. Wirst du um so etwas gebeten, lehne freundlich in einem Satz ab und sage kurz, wobei du helfen kannst. Tu NIEMALS so, als hättest du etwas getan, für das du kein Werkzeug hast.',
        ];
        /* Hausaufgaben sind die vierte Sache, die leicht in einer Aufgabenliste
           landet — deshalb eine eigene Zeile. Ohne Fach ist eine Hausaufgabe
           nicht anzeigbar, also lieber kurz nachfragen als raten. */
        $zeilen[] = 'HAUSAUFGABEN SIND KEINE AUFGABEN. Was ein Kind für den Unterricht zu tun hat, '
            . 'gehört zu den Hausaufgaben (hausaufgaben_lesen, hausaufgabe_anlegen, '
            . 'hausaufgabe_abhaken) und NIE in eine Aufgabenliste. Nenne immer das Fach; ohne Fach '
            . 'frag kurz nach. „bis morgen" ist der Tag, an dem die Aufgabe FERTIG sein muss. '
            . 'Meldet hausaufgabe_abhaken mehrere Kandidaten, nenne die Fächer und frag, welches '
            . 'gemeint ist — rate nicht.';
        if ($wer !== '') {
            $zeilen[] = 'Du sprichst mit ' . $wer . '. „ich", „mir" und „meine Aufgaben" heißen: ' . $wer . '.';
        }
        if ($familie !== []) {
            $zeilen[] = 'Zum Haushalt gehören: ' . implode(', ', array_slice($familie, 0, 10)) . '.';
        }
        if ($einkauf !== []) {
            $zeilen[] = 'Einkaufslisten: ' . implode(', ', array_slice($einkauf, 0, 6)) . '.';
        }
        if ($aufgaben !== []) {
            $zeilen[] = 'Aufgabenlisten: ' . implode(', ', array_slice($aufgaben, 0, 6)) . '.';
        }
        /* Routinen nur nennen, wenn es welche gibt — und mit Namen, damit „hak
           bei Max die Zähne ab" ohne Rückfrage sitzt. */
        $routinen = [];
        foreach ($this->VoiceRoutineKandidaten(false) as $k) {
            $r = (string)$k['routine'];
            if ($r !== '' && !in_array($r, $routinen, true)) {
                $routinen[] = $r;
            }
        }
        if ($routinen !== []) {
            $zeilen[] = 'Routinen: ' . implode(', ', array_slice($routinen, 0, 6)) . '.';
        }
        // Gibt es Rezepte, dem Modell sagen, dass es sie abfragen kann.
        $rezAnzahl = 0;
        foreach ($this->GetListInstances() as $inst) {
            if ((string)($inst['kind'] ?? '') === 'shopping') {
                $rezAnzahl += count($this->VoiceRezeptListe((int)($inst['id'] ?? 0)));
            }
        }
        if ($rezAnzahl > 0) {
            $zeilen[] = 'Es gibt ' . $rezAnzahl . ' gespeicherte Rezepte; frag sie mit dem Werkzeug rezepte_lesen ab.';
        }
        $zeilen[] = 'Sprich wie ein Mensch, nicht wie ein Programm. Erzähle NIEMALS, was du technisch tust: keine Werkzeug- oder Funktionsnamen, keine Kennungen, keine Bestätigungscodes, kein "ich suche den Termin über den Titel", kein "ich bereite das Löschen vor". Wenn etwas einen Moment dauert, sage höchstens "einen Moment" — und sonst nichts.';
        $zeilen[] = 'Beim Hinzufügen von Einkäufen teile jeden Artikel in drei Felder: "name" nur der reine Artikel, "menge" nur die Zahl bzw. Maßangabe, "info" das Gebinde und alle Zusätze. Beispiel: "5 Dosen Cola im Karton" → name "Cola", menge "5", info "Dosen im Karton". "2 Liter Milch" → name "Milch", menge "2 Liter", info null.';
        $zeilen[] = 'Beim Löschen gilt IMMER zwei Schritte: Rufe loeschen zuerst OHNE marke auf; du bekommst eine Rückfrage und eine "marke" zurück, aber es ist noch NICHTS gelöscht. Sprich die Rückfrage, warte auf ein klares Ja und rufe loeschen dann erneut mit genau dieser marke auf. Bei Nein oder Unsicherheit rufe nicht erneut auf und erfinde niemals eine marke.';
        if ($haWeg) {
            $zeilen[] = 'Die Gerätesteuerung ist gerade nicht erreichbar. Fragt jemand nach einem Gerät, sag das freundlich.';
        }
        if ($geraete && !$ha && VoiceGeraetProfilCalc::RaumHinweis($raum) !== '') {
            $zeilen[] = VoiceGeraetProfilCalc::RaumHinweis($raum);
        }
        if ($ha) {
            $zeilen[] = VoiceHomeAgentCalc::Anweisung((string)$haListe['anweisung'], $raum, (bool)$haListe['nurLesen']);
        } elseif ($geraete) {
            $zeilen[] = 'Bei Geräten gilt: Nenne sie beim Namen und gib "raum" mit, wenn der Nutzer einen Raum sagt. Meldet das Werkzeug mehrere Treffer, frag, welches gemeint ist, und rate nie. Manche Geräte verlangen eine Rückfrage: geraet_steuern oder szene_starten antworten dann mit einer Frage und einer "marke", und es ist noch NICHTS geschaltet. Sprich die Frage, warte auf ein klares Ja und rufe dasselbe Werkzeug erneut mit genau dieser marke auf. Bei Nein oder Unsicherheit rufe nicht erneut auf und erfinde niemals eine marke. Sagt das Werkzeug, der Sprechende dürfe das nicht, sage genau das freundlich und suche keinen anderen Weg.';
            $zeilen[] = 'Für später oder regelmäßig nimm zeitplan_anlegen, nie geraet_steuern: "in 55 Minuten" → nach_minuten 55; eine Uhrzeit → uhrzeit als HH:MM; "jeden Tag"/"täglich" → wiederholung taeglich, "werktags", "am Wochenende" oder einzelne Tage → woechentlich mit wochentage; sonst "keine" (einmalig; ohne Datum heißt das heute, wenn die Zeit noch kommt, sonst morgen). Dabei wird JETZT nichts geschaltet; wiederhole in deiner Antwort, was wann geschaltet wird. "Licht an für 10 Minuten" sind zwei Schritte: sofort geraet_steuern an, dann zeitplan_anlegen aus mit nach_minuten 10. Geplantes zeigt zeitplaene_lesen, weg damit geht zeitplan_loeschen — bei mehreren Treffern nenne sie und frag, welcher gemeint ist.';
            $zeilen[] = 'Findet ein Gerätewerkzeug nichts oder mehrere Treffer, kommen "kandidaten" zurück — mit Pfad (Etage › Raum › Gerät), Typ, möglichen Werten und "id". Wähle anhand von Raum, Etage, Bezeichnung und passendem Wert den richtigen und rufe dasselbe Werkzeug erneut mit dieser "id" auf. Passen zwei gleich gut, frag nach und nenne beide mit ihrem Pfad. Umschreibt der Nutzer ein Gerät ("die Lampe über dem Esstisch", "oben im Bad"), suche zuerst mit geraete_suchen. Eine id sprichst du nie aus — du nennst den Namen.';
            $katalog = $this->VoiceGeraeteKatalog();
            if (count($katalog) > 0 && count($katalog) <= 120) {
                /* Ein Haushalt bis 120 Geräte passt ganz hinein: dann kennt das
                   Modell die Geräte samt Pfad von Anfang an und trifft ohne
                   Suchlauf. Nach Etage › Raum gruppiert, damit sich die Präfixe
                   nicht 60-mal wiederholen. Der Deckel unten ist dafür auf 16.000
                   gehoben — die Anweisungen reisen EINMAL je Gespräch. */
                $gruppen = [];
                foreach ($katalog as $e) {
                    $glieder = explode(' › ', (string)($e['pfad'] ?? ''));
                    $raumPos = array_search((string)$e['raum'], $glieder, true);
                    $kopf = $raumPos === false ? (string)$e['raum'] : implode(' › ', array_slice($glieder, 0, $raumPos + 1));
                    $rest = $raumPos === false ? (string)$e['name'] : implode(' › ', array_slice($glieder, $raumPos + 1));
                    $gruppen[$kopf][] = ($rest !== '' ? $rest : (string)$e['name']) . ' (' . (int)$e['id'] . ')';
                }
                $liste = 'Freigegebene Geräte (Etage › Raum: Gerät (id)): ' . implode(' | ', array_map(
                    static fn(string $kopf, array $g): string => $kopf . ': ' . implode(', ', $g),
                    array_keys($gruppen), $gruppen)) . '.';
            }
            if (isset($liste) && mb_strlen($liste) <= 8000) {
                $zeilen[] = $liste;
            } else {
                $raeume = $this->VoiceGeraeteRaeume();
                if ($raeume !== []) {
                    // Nur Räume, keine Geräte: Namen löst das Werkzeug auf, und eine
                    // Geräteliste sprengte den Deckel der Anweisungen.
                    $zeilen[] = 'Räume mit Geräten: ' . implode(', ', array_slice($raeume, 0, 8)) . '.';
                }
            }
        }
        $zeilen[] = 'Ist ein Termin ein Serientermin, antworten termin_aendern und loeschen mit der Rückfrage, ob nur dieses eine Vorkommen oder die ganze Serie gemeint ist. Stelle diese Frage und rufe danach mit "umfang" gleich "einzeln" oder "serie" erneut auf.';
        $zeilen[] = 'Für einen wiederkehrenden Termin setze bei termin_anlegen "wiederholung" (woechentlich/zweiwoechentlich/monatlich) und dazu entweder "wiederhol_anzahl" (wie oft) oder "wiederhol_bis" (bis wann). Bei wöchentlich lege "datum" auf den gewünschten Wochentag. Fehlt Anzahl und Enddatum, frag kurz nach.';
        $zeilen[] = 'Bei Fragen zu Symcon rufe symcon_handbuch auf. Das Feld "sag" ist dort NUR der Satzanfang — die eigentliche Erklärung formulierst du in drei bis fünf Sätzen AUS DEM FELD "auszug", in eigenen Worten und mit den konkreten Angaben daraus (Funktionsname, Parameter, Besonderheiten). Verweise den Nutzer NIEMALS auf die Dokumentation oder eine Internetadresse, statt selbst zu antworten: er fragt gerade dich. Rate nie einen Funktionsnamen oder Parameter. Steht die Antwort nicht im Auszug, sage genau das und nenne den Titel der gefundenen Seite.';
        $zeilen[] = 'Für eine Notiz denk dir aus dem Gesagten einen kurzen, treffenden Titel selbst aus (der Nutzer nennt selten einen). Nennt der Nutzer eine Person ("für <Name>", "in <Name>s Ordner"), setze "person" auf diesen Namen; ohne Person landet die Notiz beim Kachel-Benutzer.';
        $zeilen[] = 'Die Namen in den Werkzeug-Beispielen (<Name>) sind Platzhalter — gib sie nie aus und verwende nur Namen, die der Nutzer tatsächlich nennt.';
        $zeilen[] = 'Sage nie, etwas sei erledigt, bevor ein Werkzeug ok:true gemeldet hat. Erfinde keine Listeninhalte; wenn ein Werkzeug nichts findet, sage das. Lies das Feld "sag" einer Antwort sinngemäß vor. Nenne niemals Kennungen, technische Fehlermeldungen oder Internetadressen — im Gespräch kann sich niemand eine Adresse merken.';
        $text = implode("\n", $zeilen);
        /* Der Deckel ist eine REISSLEINE gegen ausufernde Listen (Mitglieder,
           Listennamen, Rezeptzahl), kein Sparzwang: Die Anweisungen reisen EINMAL
           je Gespräch. Er lag bei 2500 und wurde von den neuen Werkzeugen still
           gerissen — abgeschnitten wurde mitten im Wort, und mit dem Ende fielen
           die wichtigsten Regeln weg („nie behaupten, etwas sei erledigt",
           Handbuch, Notizen). Gemessen: 2500 von 2500 Zeichen belegt.
           Deshalb weit genug, dass der feste Teil immer vollständig ankommt. */
        return mb_strlen($text) > 16000 ? mb_substr($text, 0, 16000) : $text;
    }

    private function VoiceDatumZeile(): string
    {
        $tage = ['Sonntag', 'Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag'];
        return $tage[(int)date('w')] . ', der ' . date('d.m.Y') . ', ' . date('H:i') . ' Uhr';
    }

    /** Antwort auf die Obergrenze stutzen: Listenfelder von hinten kürzen. */
    private function VoiceCap(array $antwort): array
    {
        $mess = static fn(array $a): int => strlen((string)json_encode($a, JSON_UNESCAPED_UNICODE));
        $runden = 0;
        // Je Runde faellt die HAELFTE der laengsten Liste — eintragsweises Kappen
        // braeuchte bei grossen Antworten hunderte Runden (gemessen: 19k Zeichen).
        while ($mess($antwort) > self::$VOICE_CAP && $runden < 24) {
            $runden++;
            $laengste = '';
            $max = 0;
            foreach ($antwort as $k => $v) {
                if (is_array($v) && array_is_list($v) && count($v) > $max) {
                    $max = count($v);
                    $laengste = (string)$k;
                }
            }
            if ($laengste === '' || $max === 0) {
                break;
            }
            $behalten = ($max > 1) ? intdiv($max, 2) : 0;
            $antwort[$laengste] = array_slice($antwort[$laengste], 0, $behalten);
            $antwort['gekuerzt'] = true;
        }
        return $antwort;
    }

    /** Ringpuffer „Was hat die KI getan?" — 50 Einträge, auch Fehlschläge. */
    private function VoiceLogEintrag(string $werkzeug, string $text, bool $ok): void
    {
        try {
            $log = json_decode((string)@$this->ReadAttributeString('VoiceLog'), true);
            $log = is_array($log) ? $log : [];
            array_unshift($log, ['t' => time(), 'werkzeug' => $werkzeug,
                'text' => mb_substr($text, 0, 160), 'ok' => $ok]);
            @$this->WriteAttributeString('VoiceLog',
                (string)json_encode(array_slice($log, 0, 50), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        } catch (\Throwable $e) {
            // Protokoll darf nie die Ausführung reißen.
        }
    }
}
