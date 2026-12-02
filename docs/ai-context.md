# AI-Projektkontext

Shiller konfiguriert den vom Aufrufer bereitgestellten AI Harness anhand
von `.shiller.yml`. Die Anwendung entscheidet ueber die Bearbeitungsrechte,
die Speicherung und die Benutzerinteraktion.

## Konfiguration

Die [kommentierte .shiller.yml](.shiller.yml) enthält die vollständige
Konfiguration einschließlich aller AI-Felder, Defaults und Voraussetzungen.
Der folgende Ausschnitt zeigt die AI-Projektkonfiguration.

Die Projektwurzel ist der Ordner der .shiller.yml, nicht der Document Root.
Bei getrennten Roots beide beim Repository angeben.

```yaml
version: 1.0
adapter: jekyll-polyglot:1.0
context_files:
  - .shiller.d/static-context.md
  - .shiller-context.d/project.md
user_rules_file: .shiller.d/user-rules.md
skills_dir:
  - node_modules/@leuffen/themejs2/skills
  - .shiller-skills
onsite_editor:
  instruction_file: .shiller-onsite-editor.md
ai:
  web_access: true
```

skills_dir akzeptiert weiterhin einen einzelnen String. Der Harness entdeckt
alle Skills rekursiv; Skripte werden nicht freigegeben. Ohne Angabe gilt der
bisherige ThemeJS2-Default. Das bestehende Konfigurationsfeld
`onsite_editor.instruction_file` bleibt erhalten und gilt fuer alle konfigurierten
AI-Kontexte. Die optionale Instruction-Datei wird relativ zur Projektwurzel
aufgeloest und als dauerhafter `DeveloperPrompt` eingebunden. Projektkontext aus
`context_files` (Dateipfad oder geordnete Liste) und die vorhandenen
AI-Einstellungen bleiben aktiv. Ohne Feld wird nur eine vorhandene
`.shiller-context.d/project.md` geladen. Andere Dateien werden nicht
automatisch als Projektkontext eingebunden.
Webzugriff ist bei aktivierter Konfiguration verfuegbar. Die Anwendung
kann die Nutzung auf ausdrueckliche Benutzeranfragen beschraenken.

## AI Harness eines Projekts konfigurieren

Die projektweite AI-Konfiguration erfolgt auf einem vom Aufrufer
bereitgestellten, noch nicht gestarteten Context. Der ShillerRepository
verwendet dazu seine bereits geladene .shiller.yml.

```php
$site = new \Leuffen\Shiller\Access\ShillerRepository('/srv/site/docs', projectRoot: '/srv/site');
$context = new \Phore\AiHarness\AiContext();
$site->configureAiHarness($context);
```

Der Context enthaelt danach Projektkontext, User Rules, Skills, konfigurierte
Developer-Anweisungen und Runtime-/Web-Einstellungen. Die Instanz bleibt
unveraendert in ihrer Identitaet; es gibt keinen Clone. Die Methode
registriert Templates und konfigurierte Kontextdateien als read-only
Dateisysteme sowie die einzelne konfigurierte User-Rules-Datei.
Mit `allowUserRulesEdit: true` kann ein autorisierter Aufrufer ausschliesslich
diese bestehende Datei zur Bearbeitung freigeben. Ohne Freigabe bleibt sie
read-only. Neue Regeln duerfen nur nach ausdruecklichem Speicherauftrag oder
Bestaetigung gespeichert werden.

Das Website-Dateisystem registriert der Aufrufer separat mit eigener Policy.
Dabei muss `getAiResourceWriteIgnore()` zusaetzlich zu den auftragsbezogenen
Schreibbeschraenkungen in `FileSystemPolicy::writeIgnore` eingehen. So bleiben
die separat registrierten Ressourcen auch bei breiten Website-Presets
geschuetzt.

### Nachrichten und Folgeaufrufe

Shiller trennt dauerhafte Anwendungsregeln, aktuelle Aufrufregeln und
Projektquellen. Die Zuordnung setzt einen aktuellen `phore/ai-harness`
mit `DeveloperPrompt` und `AiInstruction` voraus.

| Inhalt | Kanal und Lebensdauer |
|---|---|
| `onsite_editor.instruction_file` | `DeveloperPrompt`: eine Developer-Nachricht beim Start der Conversation. |
| Dauerhafter Ressourcenschutz, YAML-/JSON-Regeln | `DeveloperPrompt` beim Conversation-Start. |
| Aktuelle Schreibsperren und Admin-Opt-in | `AiInstruction`: nur `shiller.writeDeny` (JSON-Liste) und `shiller.protectedWrites` (Boolean) je API-Aufruf; Feldbedeutung im `DeveloperPrompt`. |
| `context_files`, User Rules | Benutzerkontext beim Start; User Rules als versionierter SHA-256-Snapshot, nicht als Developer-Regeln. |
| Skill-Inhalte | Initial geladene Workflow-Skills als Benutzerkontext; weitere Skills und References als Ergebnis ihres Lade-Tools. |
| Tool-Definitionen | Separates `tools`-Feld; der Harness stellt die aktuell registrierten Tools erneut bereit. |

Bei Fortsetzung ueber `previous_response_id` bleibt der vorherige Verlauf
verfuegbar. Vorbereitete Developer-Nachrichten und Projektquellen werden deshalb
nicht erneut angehaengt. Das aufrufbezogene Feld `instructions` wird dagegen
nicht automatisch uebernommen. Der Harness sendet nur die aktuellen
Policy-Daten und weitere aufrufbezogene Anweisungen erneut.

Die Factory wird einmal auf dem frischen Context konfiguriert. Aenderungen
an der dauerhaften Instruction-Datei erfordern eine neue Conversation oder
ein ausdrueckliches Developer-Update durch die Anwendung. Ein erneutes
Konfigurieren vor `resumeFromResponseId()` ersetzt keine bereits gespeicherte
Developer-Nachricht. Nach Änderungen an dauerhaften Regeln eine neue
Conversation starten. Für User Rules kann der Aufrufer den vorbereiteten
Snapshot über `ShillerAiContextFactory::getUserRulesPrompt()` abrufen:
Bei einer fortgesetzten Conversation nur eine geänderte Version als neuen
User-Turn übergeben. Projektfakten und fehlende oder veraltete Regel-Snapshots
bei Bedarf über die registrierten Dateisysteme lesen.

Der Harness fuegt den Skill-Katalog als Developer-Nachricht am Anfang ein und
aktualisiert ihn nur bei geaenderten Katalogdaten. Vollstaendige Skill-Dateien
gehoeren nicht in jede Developer-Nachricht. Ein `initialLoad`-Workflow-Skill
wird einmal zu Beginn geladen. `skill_load` und das Nachladen von References
liefern Tool-Ergebnisse, aus denen keine weiteren Developer-Nachrichten
erzeugt werden.

Beim CLI-Befehl `context build` wird die bestehende `project.md` ausschliesslich
als editierbarer `targetText` uebergeben. Bereits im Auftrag bereitgestellte
Kontextdateien werden nicht nochmals in den vorbereiteten Kontext kopiert.
Ihre registrierten read-only Dateisysteme und Schreibsperren bleiben erhalten.

Siehe OpenAI-Dokumentation zu
[Conversation State](https://developers.openai.com/api/docs/guides/conversation-state)
und [Function Calling](https://developers.openai.com/api/docs/guides/function-calling).

### Geschützte Projektressourcen bewusst freigeben

Standardmäßig bleiben konfigurierte Skill-Verzeichnisse, Templates,
Kontextdateien und Developer-Anweisungen auch bei einem umfassenden
Website-Edit-Preset schreibgeschützt. Für vertrauenswürdige
Entwicklungsprojekte kann der Administrator dies in der Projektkonfiguration
explizit ändern:

```yaml
ai:
  allow_protected_resource_writes: true
```

Der Default ist `false`; nur der YAML-Boolean `true` aktiviert die Option.
Bei aktivierter Option entfernt `getAiResourceWriteIgnore()` die zusätzlichen
Schreibsperren für diese projektinternen Ressourcen. Ein Skill unter
`AGENTS/` kann dann beispielsweise über das Website-Dateisystem geändert
werden, sofern das vom Aufrufer gewählte Preset diesen Pfad freigibt.
Die Option erlaubt dort auch Anlegen, Löschen und Verschieben, soweit die
jeweilige Policy diese Operationen erlaubt. Sie gewährt selbst keine Rechte.

Die separaten Context- und Template-Dateisysteme bleiben read-only.
Externe Ressourcen, die Projektwurzel-Grenze und andere Schutzregeln der
Anwendung bleiben unverändert. `.shiller.yml` bleibt geschützt, damit die
AI die Option nicht selbst aktivieren kann. Die User-Rules-Datei bleibt
ausschließlich über ihre eigene autorisierte Schnittstelle editierbar.

**Sicherheit:** Änderungen an Skills, Kontext und Developer-Anweisungen können
die Anweisungen späterer AI-Aufträge verändern. Die Option daher nur in
vertrauenswürdigen Entwicklungsprojekten aktivieren und Änderungen prüfen.
Der AI Harness erhält die aktuellen Shiller-Sperrmuster und eine Erklärung,
warum diese Ressourcen geschützt sind. Ein breiteres Preset allein hebt
die Shiller-Sperre nicht auf.

Standalone-CLI-Workflows nutzen denselben internen Konfigurator und
ergaenzen ihre eigenen Quellen und Basis-Skills. Explizite Workflow-Overrides
bleiben auf den jeweiligen Workflow begrenzt.

## Static Context und dauerhafte User Rules

`.shiller.d/static-context.md` beschreibt die technische Funktionsweise und
allgemeinen Schreib- und Bearbeitungsregeln der Website, ohne individuelle
Daten. Über `context_files` wird sie read-only als Kontext eingebunden.
Design- und Entwicklungsaufgaben werden gemeldet; keine HTML-, CSS- oder
Script-Workarounds in Markdown.


Mit `user_rules_file` wird eine einzelne Markdown-Datei in der Projektwurzel
als dauerhafte Sammlung bestätigter Projektfakten und Benutzerregeln eingerichtet. Die Datei muss
bereits existieren; ohne Eintrag oder mit `null` bleibt die Funktion aus.
Verwende eine separate Regeldatei, keinen Developer-Prompt, Skill oder
Konfigurationsdatei. Beispiel für ihren Inhalt:

```markdown
# User Rules

## Global
- Alle Texte in verständlicher Sprache formulieren.
- Keine unbelegten Versprechen.

## Page: index.md
- Einleitung kurz halten.

## Page: _intl/en/index.md
- Britisches Englisch verwenden.
```

Die gemeinsame Repository-Konfiguration liest die Datei vor der Bearbeitung.
Globale Regeln gelten für alle Seiten, Page-Regeln nur für den exakten
Document-Root-relativen Quellpfad und haben dort bei Stilpräferenzen Vorrang.
Die AI nutzt den vollständigen aktuellen Snapshot, ohne unveränderte Regeln
erneut zu lesen. Fehlt die aktuelle Version im Kontext, liest sie die Datei.
Vor Änderungen die Datei lesen, danach erneut lesen und das Ergebnis
bestätigen. Änderungen nur auf ausdrücklichen Benutzerwunsch.
Einmalige Änderungswünsche werden nicht automatisch zu dauerhaften Regeln.
Bei neuen oder geänderten Stammdaten fragt die AI, ob diese dauerhaft in
`user-rules.md` übernommen werden sollen. Erst nach ausdrücklicher Zustimmung
oder direktem Speicherauftrag darf sie die Datei ändern. Die Datei ist die
zentrale Wissensquelle für bestätigte Fakten; die tatsächlichen Datenquellen
der Website bleiben für die Darstellung maßgeblich.

Die einzelne bestehende Regeldatei ist nur nach expliziter Freigabe
ueber `configureAiHarness($context, allowUserRulesEdit: true)` beschreibbar.
Andere Dateien werden dadurch nicht freigegeben. Die Erkennung eines
Speicherauftrags ist eine Prompt-Anweisung, keine technische Intent-Pruefung.

## Seitenindex

`$site->getPageIndexCsv()` liefert die vorhandenen Markdown-Seiten und
Uebersetzungen mit Document-Root-relativen Pfaden, Titeln, URLs,
Veroeffentlichungsstatus und Sprache. Die URLs stammen vom Shiller-Adapter;
bei unveroeffentlichten Seiten bleiben sie leer. Die Methode startet keine
AI-Anfrage. Die Anwendung kann den Index bei Bedarf als TextPrompt mitgeben.
