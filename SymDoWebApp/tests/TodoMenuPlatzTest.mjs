// Platz des „…"-Menüs der Aufgaben (01.12.2026): sind Titel und Listen-Umschalter
// aus, wandert der Knopf in die Eingabezeile und die Kopfzeile entfällt. Die
// Funktion wird aus der Web-App gelesen und mit einer Attrappe für das Dokument
// gefahren; dazu Riegel für Einbau, Klick, Menürichtung und die Kopie in der Kachel.
//
//   node SymDoWebApp/tests/TodoMenuPlatzTest.mjs
import { readFileSync } from 'node:fs';

const html = readFileSync(new URL('../module.html', import.meta.url), 'utf8');
let fehler = 0;
let anzahl = 0;
const pruefe = (name, ist, soll) => {
  anzahl++;
  const a = JSON.stringify(ist), b = JSON.stringify(soll);
  if (a !== b) { fehler++; console.log(`FEHL ${name}\n     ist:  ${a}\n     soll: ${b}`); } else { console.log(`OK   ${name}`); }
};
const m = html.match(/\nfunction todoMenuPlatz\([^)]*\) \{[\s\S]*?\n\}/);
if (!m) throw new Error('todoMenuPlatz nicht gefunden');

/** titel/wahl/zeile: sichtbar? → wo steht was nach dem Aufruf. */
const lauf = (titel, wahl, zeile, menuAn) => {
  const el = (sichtbar) => ({ style: { display: sichtbar ? '' : 'none' } });
  const teile = {
    todoTitle: el(titel), todoSwitcher: el(wahl), todoInputbar: el(zeile),
    btnTodoMenu: el(true), btnTodoMenuUnten: el(false), kopf: el(true),
  };
  const document = {
    getElementById: (id) => teile[id] || null,
    querySelector: (s) => (s === '#screen-todos .screen-head' ? teile.kopf : null),
  };
  new Function('document', `${m[0]}; todoMenuPlatz(${menuAn});`)(document);
  const an = (t) => t.style.display !== 'none';
  return { kopf: an(teile.kopf), oben: an(teile.btnTodoMenu), unten: an(teile.btnTodoMenuUnten) };
};

pruefe('Titel an: alles wie bisher, Knopf oben', lauf(true, false, true, true), { kopf: true, oben: true, unten: false });
pruefe('Listen-Umschalter an (mehrere Listen): Knopf oben', lauf(false, true, true, true), { kopf: true, oben: true, unten: false });
pruefe('Titel und Umschalter aus, Eingabezeile an: Knopf unten, Kopfzeile weg', lauf(false, false, true, true), { kopf: false, oben: false, unten: true });
pruefe('Eingabezeile aus: Knopf bleibt oben (sonst kein Weg zur Sortierung)', lauf(false, false, false, true), { kopf: true, oben: true, unten: false });
pruefe('Kein Menü, Kopf leer: leere Kopfzeile entfällt', lauf(false, false, true, false), { kopf: false, oben: false, unten: false });
pruefe('Kein Menü, Titel an: Kopfzeile bleibt ohne Knopf', lauf(true, false, true, false), { kopf: true, oben: false, unten: false });
pruefe('Zurück nach oben, wenn der Titel wieder an ist', (() => {
  const el = (s) => ({ style: { display: s ? '' : 'none' } });
  const t = { todoTitle: el(false), todoSwitcher: el(false), todoInputbar: el(true), btnTodoMenu: el(true), btnTodoMenuUnten: el(false), kopf: el(true) };
  const document = { getElementById: (id) => t[id] || null, querySelector: () => t.kopf };
  const f = new Function('document', `${m[0]}; return todoMenuPlatz;`)(document);
  f(true); t.todoTitle.style.display = ''; f(true);
  return [t.kopf.style.display, t.btnTodoMenu.style.display, t.btnTodoMenuUnten.style.display];
})(), ['', '', 'none']);

// Riegel: Einbau
pruefe('Knopf steht in der Eingabezeile der Aufgaben, anfangs verborgen',
  /<div class="inputbar" id="todoInputbar">[\s\S]{0,700}?<button id="btnTodoMenuUnten" class="round-btn secondary"[^>]*style="display:none;"/.test(html), true);
pruefe('Beide Renderwege rufen todoMenuPlatz', (html.match(/\n  todoMenuPlatz\(/g) || []).length, 2);
pruefe('Niemand sonst schaltet den oberen Knopf', /btnTodoMenu'\)[\s\S]{0,60}?menuBtn\.style\.display/.test(html), false);
pruefe('Klick auf den unteren Knopf öffnet dasselbe Menü',
  html.includes("document.getElementById('btnTodoMenuUnten').addEventListener('click', (e) => openTodoMenu(e.currentTarget));"), true);
pruefe('Menü klappt an der Eingabezeile nach oben', html.includes("anchor.closest('.tabbar') || anchor.closest('.inputbar')"), true);
pruefe('In niedrigen Kacheln rollt das Menü statt oben herauszuragen',
  /leiste\.classList\.contains\('inputbar'\)\) \{\s*pop\.style\.maxHeight = Math\.max\(120, leiste\.getBoundingClientRect\(\)\.top - 14\) \+ 'px';\s*pop\.style\.overflowY = 'auto';/.test(html), true);
const kachel = readFileSync(new URL('../../SymDoToDoList/module.html', import.meta.url), 'utf8');
pruefe('Die Aufgaben-Kachel trägt dieselbe Fassung',
  [kachel.includes(m[0]), kachel.includes('id="btnTodoMenuUnten"')], [true, true]);

console.log(`\n${anzahl - fehler} von ${anzahl} bestanden`);
process.exit(fehler ? 1 : 0);
