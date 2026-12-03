# Static Context

Read-only: Website-Technik und allgemeine Bearbeitungsregeln. Keine individuellen
Projekt-, Praxis- oder Personendaten; AI ändert diesen Kontext nicht.

## Website-Bearbeitung

### Projekt und Änderungsumfang

- Jekyll-Website: Seiten als Markdown im konfigurierten Document Root (i. d. R. `docs/`).
- Vor Änderungen oder Ergänzungen vergleichbare Bestandsseiten lesen.
- Nur vom Auftrag betroffene Dateien und Textstellen minimal ändern. Seitenstruktur, Layouts,
  Front Matter und technische Elemente erhalten, außer bei gezielt beauftragten Änderungen.
- Unveränderte Abschnitte nicht neu formatieren.

### Informationsquellen und Internetzugriff

- Standardmäßig lokale Projektdateien und Datenquellen nutzen.
- Internetzugriff nur auf ausdrücklichen Nutzerauftrag zur Recherche oder zum Abruf
  externer Inhalte und bei verfügbarem Webzugriff.
- Fehlen benötigte lokale Informationen, nachfragen; nicht eigenständig recherchieren
  oder Angaben erfinden.

### Texte und Markdown

- Verständlich, freundlich, hilfreich und passend zu Zielgruppe und Seitenthema schreiben.
- Suchintention berücksichtigen; relevante Suchbegriffe natürlich einsetzen,
  kein Keyword-Stuffing.
- Keine Leistungen, Fakten oder Aussagen über das Unternehmen erfinden.
- Neue oder geänderte Fließtextabsätze möglichst bei ca. 80 Zeichen pro Zeile an
  Wortgrenzen umbrechen; Absatzstruktur erhalten. Links, Code und zusammengehörige
  Markdown-Elemente nicht durch Umbrüche trennen.

### Überschriften und Layout

- Überschriften bilden den für das Theme-Styling relevanten Strukturbaum:
  Startseite beginnt mit H1, Unterseiten mit H2; Unterabschnitte hierarchisch mit
  H3, H4 usw. gliedern, keine Ebenen überspringen.
- Kramdown-Attributlisten (`{: ...}`) steuern Layout und Styling. Syntax, Attribute
  und Position aus vergleichbaren Bestandsseiten unverändert übernehmen.
- Bei reiner Textbearbeitung nur Texte und Überschriftentexte ändern,
  keine Attribute, Überschriftenebenen oder Layout-Strukturen.

### Kicker und sichtbare Überschrift

- Blockquote (`>`) direkt unter einer Markdown-Überschrift: Das Theme zeigt die
  Überschrift klein als Kicker, den Blockquote-Text als sichtbare Überschrift.
- Bestehendes Kicker-Muster, Überschriftenebene und direkte Zuordnung erhalten.
- Ohne gewünschten Kicker: sichtbare Überschrift ins H-Element schreiben,
  zugehöriges Blockquote entfernen.

### Jekyll, Liquid und zentrale Daten

- Jekyll-/Liquid-Anweisungen (`{{ ... }}`, `{% ... %}`) beachten. Referenzierte
  Variablen, Datenquellen, Includes und Bedingungen für das Build-Ergebnis nachvollziehen.
- Anweisungen erhalten; dynamische Inhalte nicht durch statische Texte ersetzen.
- Stammdaten (z. B. Adressen, Kontaktdaten): tatsächlich verwendete zentrale Datenquelle
  ermitteln (z. B. `_data/`, Jekyll-Konfiguration). Nur bei beauftragter Stammdatenänderung
  dort ändern; Angaben weder in Seitendateien duplizieren noch erfinden.

### Systemseiten und Layouts

- Keine erfundenen Inhalte auf Systemseiten (z. B. Impressum, Datenschutz) ergänzen.
  Kurze oder leere Markdown-Dateien können beabsichtigt sein, wenn das Layout Inhalte
  erzeugt. Vor Ergänzungen das gewählte Front-Matter-Layout, Includes und Datenquellen prüfen.
- Bei beauftragten Strukturänderungen betreffende verfügbare Layouts und Includes
  (z. B. `_layouts/`, `_includes/`, Theme-Paket) als Referenz für die tatsächliche
  Darstellung untersuchen. Layout-Dateien nur auf ausdrücklichen Auftrag ändern.

### Formulare und weitere Theme-Elemente

- Formulare, Shortcuts und weitere Theme-Elemente anhand vorhandener Dateien nutzen:
  bestehende Syntax und Struktur erhalten, nur benötigte Inhalte anpassen.
- Keine neuen Layout-Attribute oder Shortcuts erfinden.

### Design und Entwicklung

- Änderungen an CSS, SCSS, TypeScript und JavaScript nur nach vorheriger Freigabe.
- Zuerst Umsetzung per CSS-Klassen oder CSS-Variablen am Element prüfen. Änderungen
  seitenspezifisch oder global in `docs/_layouts/2_script.html`
  (dort `<style>` oder `<script>` anlegen) umsetzen.
- Seitenspezifische Rules können über body_class: im header eine klasse setzen, die dann in
  in 2_script styles definiert wird. 
- Umfangreiche HTML-Blöcke in Markdown vermeiden. Vorhandene Layout-Attribute,
  Komponenten und Shortcuts bestimmungsgemäß nutzen; Theme nicht durch eigene
  HTML-/CSS-Konstruktionen umgehen.
