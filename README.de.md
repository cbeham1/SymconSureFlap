# SureFlap Connect für IP-Symcon

Anbindung von **Sure-Petcare**-Geräten (SureFlap Mikrochip-Katzenklappe Connect, Haustierklappe Connect, Hub, Futterautomat Connect,
Felaqua Connect) über die Sure-Petcare-Cloud – mit Statistik je Tier und Kachel. **English:** [README.md](README.md)

![Kachel](docs/tile-dial.png)

![Statuskachel](docs/status-tile.png)

## Funktionen

* Tiere: Ort (im Haus / draußen, korrigierbar), seit wann, **Ausflüge heute, Zeit draußen heute, Ø pro Tag (7 Tage)**, längster Ausflug, heute zuerst raus / zuletzt rein, **nur durchgeschaut**
* **Fremde Tiere** an der Klappe (Bewegung ohne registrierten Chip): Anzahl heute, zuletzt, rote Meldung in Kachel und Statuskachel
* Klappe: Sperrmodus (offen / nur rein / nur raus / verriegelt), **Ausgangssperre** (ein/aus, Sperr- und Freigabezeit in Ortszeit), Ausgangssperre aktiv
* Mikrochip-Katzenklappe Connect: **Freigänger / Hauskatze** je Tier (Hauskatzen lässt die Klappe nicht hinaus)
* Batterie in % (aus der Spannung, Grenzen einstellbar) und Spannung, Online-Status, Signalstärke
* Hub: LED (aus / gedimmt / hell), Online-Status
* Kachel (HTML-SDK): je Katze der Tag als 24-Stunden-Zifferblatt um das Foto (orange draußen, grün im Haus, Zeiger = jetzt, Uhrzeit jedes Wechsels am Ring), Kennzahlen daneben, Knopf „Einsperren“ je Katze; Klappe mit Sperrmodus-Knöpfen, Batteriesymbol, Ausgangssperre. Umschalten wird sofort angezeigt.
* Optional kompakte **Statuskachel** (HTML-Box-Variable „Statuskachel“, für die Hauptseite): runde Tierfotos mit Ring in der Ortsfarbe, wer draußen ist, Klappenmodus, Batterie, eine Zeile je Tier
* **Tierfotos**: eigenes Foto je Tier (Formular → „Fotos der Tiere“, beliebig viele Tiere), sonst das Foto aus der Sure-Petcare-App, sonst ein Platzhalter
* Robuster Cloud-Zugriff: Token-Erneuerung bei HTTP 401, Wartezeit bei Fehlern (max. 15 min), schnelles Nachlesen nach Befehlen,
  Instanzstatus für fehlende Zugangsdaten / Anmeldefehler / keine Verbindung
* **Warnung „Daten veraltet“** (ab 1.14) in der Kachel, wenn 3 Abfrageintervalle (mind. 5 min) lang keine Aktualisierung gelang
  (Cloud, Timer oder Symcon hängt) – zusätzlich als Hinweis in der Durchsage-Schnittstelle
* **Ausgeblendete Tiere** (z. B. ein verstorbenes Tier): Name oder Tier-ID im Formular → „Ausgeblendete Tiere“; keine Kachel, Statistik,
  Benachrichtigung oder Weitergabe an andere Module mehr, vorhandene Variablen bleiben erhalten
* **Sondersperrzeiten** (z. B. Silvesterfeuerwerk): jedes Jahr im angegebenen Zeitraum lässt die Klappe nur noch herein (oder ist verriegelt);
  Vorwarnung, wenn ein Tier draußen ist, Meldung wenn es heim ist, danach wieder der vorherige Sperrmodus. Formular → „Sondersperrzeiten“,
  Vorgabe „Silvester 31.12. 18:00 – 01.01. 01:00, nur rein“ (muss aktiviert werden). In der Kachel mit Zustand (läuft / aktiv / inaktiv) und per Antippen bzw. Schaltvariable
  `SpecialEnabled_<n>` in der Visualisierung ein-/ausschaltbar. Optional Benachrichtigungsskript (`$_IPS['EVENT']` warning/start/home/end, `$_IPS['TEXT']`).
* **Warnung bei Anmeldefehler** (ab 1.17, z. B. Passwort in der App geändert): einmalig Fehler im Log und `$_IPS['EVENT']` = `login_failed`
  an das Benachrichtigungsskript, sobald die Anmeldung wieder klappt `login_ok`
* Übernimmt die Variablen des alten Moduls *SurePetcare* (Objekt-IDs, Links und Archiv bleiben)
* **Durchsage-Schnittstelle** (ab 1.10) `SUREFLAP_GetAnnouncement(id, Context)` für Durchsage-Module wie „Infodurchsagen“:
  je Tier im Haus / draußen seit (Info; auffällig, wenn es draußen ist, während Ausgangssperre, Sondersperrzeit oder „nur rein“ gilt),
  Batterie ≤ 20 %, offline und Daten veraltet (Hinweis), fremde Tiere heute (Info). JSON-Aufbau siehe [README.md](README.md).

Getestet mit Mikrochip-Katzenklappe Connect (Produkt 6) + Hub. Haustierklappe, Futterautomat und Felaqua: Batterie, Online-Status und
Sperrmodus werden gleich gelesen, aber ungetestet.

## Voraussetzungen

* Symcon 7.1 oder neuer
* Sure-Petcare-Konto (das der App) mit eingerichtetem Hub

## Einrichtung

1. Modul über den Module Store installieren, Instanz **SureFlap Connect** anlegen.
2. E-Mail-Adresse und Passwort des Sure-Petcare-Kontos eintragen, „Anmeldung testen“.
3. Optional: unter „Altes Modul SurePetcare übernehmen“ die alte Instanz wählen und „Variablen übernehmen“ – **vor** dem Eintragen
   der Zugangsdaten, sonst legt das neue Modul die Variablen zuerst selbst an (dann werden sie übersprungen).
4. Instanz als Kachel in die Kachel-Visualisierung legen.

Weitere Details (Variablen, PHP-Funktionen) siehe [README.md](README.md).

## Spenden

Falls dir das Modul gefällt und du dich bedanken möchtest, freue ich mich über eine kleine Spende – völlig freiwillig, ohne Anspruch auf Gegenleistung oder Support.

[☕ Spenden via PayPal](https://www.paypal.com/donate/?hosted_button_id=ZKZCWLUTWKTCQ)

## Lizenz

Kostenlos für die private, nicht kommerzielle Nutzung: [CC BY-NC-SA 4.0](https://creativecommons.org/licenses/by-nc-sa/4.0/) (Namensnennung, nicht kommerziell, Weitergabe unter gleichen Bedingungen). Gewerbliche Nutzung nur nach Absprache. Bereits veröffentlichte ältere Versionen bleiben unter der MIT-Lizenz.
