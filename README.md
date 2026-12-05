# SystemDashboard

Systemzustand von Symcon als Kachel in der Kachel-Visualisierung: Prozessor, Arbeitsspeicher,
Datenträger, Symcon-Prozess, Meldungen und Verlauf. Design wie Maschinenmonitor / KompressorMonitor
(Poppins, RGB 84/87/90 auf RGB 240/240/240, weiße Karten, Statusfarben Grün / Gelb / Rot).

Umgesetzt nach den Wünschen vom 03.12.2026 (Ordner `Wuensche`):

| Wunsch | Umsetzung |
|---|---|
| 0 – Modul statt Skript | eigene Bibliothek, Einstellungen im Konfigurationsformular |
| 1 – Popup mit Verlauf | jede Karte mit ⤢ öffnet ihren Verlauf, 24 h / 7 Tage / 30 Tage, Min/Ø/Max, Werte beim Überfahren |
| 2 – kein Flackern | Kachel über das HTML-SDK, danach nur noch Werte statt Neuladen |
| 3 – ressourcenschonend | Live-Takt nur bei offener Kachel, Messplan, Eigenmessung, Docker-Werte |

![Dashboard](Vorschau_Dashboard.png)

## 1. Voraussetzungen

- Symcon **ab 7.1** (HTML-SDK der Kachel-Visualisierung)
- Kachel-Visualisierung. Das klassische WebFront zeigt die Kachel nicht.
- Archive Control (für den Verlauf im Popup; ohne Archiv zeigt die Hauptansicht nur die letzte Stunde)
- Schrift Poppins unter `webfront/user/fonts/` (wie beim Maschinenmonitor / KompressorMonitor):
  `Poppins-Regular`, `Poppins-SemiBold`, `Poppins-Bold` als `.woff2`, `.woff` oder `.ttf`.
  Die Kachel verweist auf `/user/fonts/…`, der Browser lädt die Dateien einmal und hält sie im Cache.

## 2. Installation

1. Ordner `SystemDashboard` in das Modulverzeichnis von Symcon kopieren (im Docker-Container das
   eingebundene Symcon-Volume, z. B. `/var/lib/symcon/modules/`) oder als Git-Repository über
   **Module Control** hinzufügen.
2. Prüfen, dass die Bibliothek „SystemDashboard“ in Module Control erscheint.
3. Instanz **SystemDashboard** anlegen (z. B. unter einer Kategorie „System“).
4. Im Formular die Einstellungen prüfen und **Übernehmen**. Oben im Formular steht, was erkannt wurde
   (Container, cgroup-Version, Limits, Archiv, Schrift).
5. In der Kachel-Visualisierung eine Kachel hinzufügen und die Instanz auswählen.
6. Alte Skripte `SystemDashboard`, `SymconMonitor` und `Systemlast` samt ihren Variablen löschen.

### Kopfzeile in der Kachel-Visualisierung

Die Kachel-Visualisierung zeigt über jeder Modul-Kachel den Kachelnamen (oben links) und das
Öffnen-Symbol ↗ (oben rechts). Damit nichts überlappt, lässt das Dashboard oben einen Streifen frei
(Standard 46 px) und verzichtet auf einen eigenen Titel. Beides lässt sich im Formular unter
**Anzeige** ändern: „Abstand oben“ (0 = kein Streifen) und „Eigenen Titel zeigen“.

### Handy (iPhone)

Ist die Kachel schmaler als 600 px, schaltet das Dashboard auf eine kompakte Ansicht:

- alle Schriften, Abstände und Diagramme werden mit einem Faktor verkleinert
  (Formular: **Größe auf dem Handy**, Standard 80 %, 50–100 %)
- Meldungen oben, darunter Prozessor / Arbeitsspeicher und Datenträger / Symcon-Prozess jeweils
  nebeneinander, dann Verlauf, System und Skripte
- Kennzahlen in den Karten als Liste statt in drei Spalten, Kartenköpfe nur mit Titel und ⤢
- „Stand“ nur mit Uhrzeit, Fußzeile ausgeblendet
- Popups über die ganze Breite, Werte im Diagramm per Antippen, Messplan ohne Spalte „Quelle“

![iPhone](Vorschau_iPhone.png)

## 3. Bedienung

| Klick auf | Popup |
|---|---|
| Verlauf | alle Kurven: Prozessor, Arbeitsspeicher, Symcon-CPU, Symcon-RAM, Skript-Threads, Datenträger, CPU-Temperatur |
| Prozessor | Kennzahlen (Container, Limit, Host, Load, Temperatur) und Verlauf |
| Arbeitsspeicher | Kennzahlen (Container, Limit, Host, Symcon) und Verlauf inkl. Symcon-RAM |
| Datenträger | Belegung, frei, gesamt, Log-Ordner und Verlauf |
| Symcon-Prozess | Eigenverbrauch des Dashboards, Messplan, aktivste Skripte, Verlauf |

- Knöpfe **24 h / 7 Tage / 30 Tage** oben im Popup (30 Tage abschaltbar im Formular).
- Linie = Durchschnitt, helle Fläche = Bereich von Min bis Max im Zeitabschnitt.
- Maus über einem Diagramm (auf dem Handy: antippen) zeigt Uhrzeit und alle Werte zu diesem Zeitpunkt.
- Schließen mit ×, Klick neben das Popup oder Escape. Das Popup bleibt bei Aktualisierungen offen.

![Popup Verlauf](Vorschau_Popup_Verlauf.png)

## 4. Betriebsarten

| | Live | Ruhe |
|---|---|---|
| Wann | mindestens eine Kachel ist geöffnet | keine Kachel offen |
| Messung | alle 10 s (einstellbar) | alle 60 s (einstellbar) |
| Werte an die Kachel | ca. 1 KB je Update | keine |
| Stichproben aktivste Skripte | alle 2 s | aus |
| Archiv | Ø der Messungen je Minute | 1 Wert je Minute |

Die Kachel meldet sich beim Öffnen und danach alle 30 s, solange sie sichtbar ist. Kommt 45 s lang kein
Lebenszeichen, schaltet das Modul auf Ruhe. Meldungen (Grenzwerte, Instanzen mit Fehler) werden auch in
Ruhe weiter geprüft.

## 5. Messplan

| Wert | Live | Ruhe | Quelle |
|---|---|---|---|
| CPU und RAM (Container und Host), Symcon-Prozess | 10 s | 60 s | `/proc`, cgroup-Dateien, `Sys_GetCPUInfo`, `Sys_GetMemoryInfo` |
| Skript-Threads, laufende Skripte | 10 s | 60 s | `IPS_GetScriptThreadList` |
| Stichproben aktivste Skripte | 2 s | aus | eigener Timer |
| Instanzen mit Fehler | sofort | sofort | Nachricht `IM_CHANGESTATUS` |
| Fehlerhafte Skripte, Anzahl Objekte, Log-Ordner | 15 min | 15 min | Listen von Symcon |
| Datenträger | 60 s | 60 s | `disk_free_space` |
| Host, Betriebssystem, Versionen, Limits | beim Start | beim Start | einmalig |
| Verlauf im Popup | beim Öffnen | – | Archiv, 5 min zwischengespeichert |

Zustände liegen im Arbeitsspeicher der Instanz (Puffer), nicht in Variablen.

## 6. Archiv-Variablen

Das Modul legt diese Variablen an und schaltet die Archivierung selbst ein (1 Wert pro Minute):

| Ident | Name | Einheit | angelegt wenn |
|---|---|---|---|
| `CPU_Container` | Prozessor Container | % | Container-Werte aktiv |
| `CPU_Host` | Prozessor Host | % | Host-Werte aktiv |
| `RAM_Container` | Arbeitsspeicher Container | % vom Limit (ohne Limit: vom Host) | Container-Werte aktiv |
| `RAM_Host` | Arbeitsspeicher Host | % | Host-Werte aktiv |
| `Symcon_CPU` | Symcon-CPU | % der verfügbaren CPU | Linux |
| `Symcon_RAM` | Symcon-RAM | MB | immer |
| `Skript_Threads` | Skript-Threads belegt | Anzahl | immer |
| `Disk` | Datenträger belegt | % | immer |
| `Temp` | CPU-Temperatur | °C | Temperatur lesbar |

Popup-Auflösung: 24 h = 5-Minuten-Werte, 7 und 30 Tage = Stundenwerte (`AC_GetAggregatedValues`).
Der Verlauf beginnt mit der Inbetriebnahme des Moduls.

## 7. Docker

- **Container:** CPU aus `cpu.stat` (cgroup v2) bzw. `cpuacct.usage` (v1), Limit aus `cpu.max` bzw.
  `cpu.cfs_quota_us`. RAM aus `memory.current` bzw. `memory.usage_in_bytes` abzüglich Datei-Cache
  (`inactive_file`), wie bei `docker stats`. Limit aus `memory.max` bzw. `memory.limit_in_bytes`.
- **Kein Limit gesetzt:** Anzeige „kein Limit“, Prozentwerte beziehen sich auf den Host.
- **Host:** `Sys_GetCPUInfo` / `Sys_GetMemoryInfo` lesen im Container die Werte des ganzen Rechners.
- **Erkennung:** `/.dockerenv`, `/run/.containerenv` oder Container-Einträge in `/proc/1/cgroup`.
  Wird der Container nicht erkannt, im Formular „Container und Host“ wählen.
- **CPU-Temperatur:** im Container meist nicht lesbar, Kurve und Variable entfallen dann.

## 8. Meldungen

| Art | Auslöser |
|---|---|
| Störung | Instanz mit Status ≥ 200, fehlerhaftes Skript, CPU/RAM/Datenträger ≥ 95 %, Temperatur ≥ 80 °C |
| Warnung | CPU/RAM/Datenträger ≥ 85 %, Temperatur ≥ 70 °C, Log-Ordner > 1.024 MB, ≥ 80 % Skript-Threads belegt, Skript läuft > 30 s |
| Hinweis | Schrift Poppins fehlt, kein Archiv gefunden |

Alle Grenzwerte sind im Formular einstellbar.

## 9. Eigenmessung

Im Popup **Symcon-Prozess** zeigt das Modul seinen eigenen Verbrauch der letzten Stunde: Betriebsart,
Dauer je Messung (Ø und Maximum), Anzahl Messungen (live / Ruhe), Rechenzeit gesamt inkl. Stichproben,
Datenmenge je Update und Archiv-Einträge pro Minute.

![Popup Symcon-Prozess](Vorschau_Popup_Symcon.png)

## 10. Funktionen

| Funktion | Beschreibung |
|---|---|
| `SYSD_Update(int $InstanceID)` | sofort messen und an offene Kacheln senden |
| `SYSD_ResetStatistik(int $InstanceID)` | Statistik der aktivsten Skripte zurücksetzen |
| `SYSD_Sample(int $InstanceID)` | intern: Stichprobe (Timer) |
| `SYSD_SlowCheck(int $InstanceID)` | intern: seltene Prüfungen (Timer, 15 min) |

## 11. Hinweise und Grenzen

- **Eigene Aufrufe:** Bei Skript-Threads und Stichproben zählen die eigenen Timer des Moduls
  („Timer: Messung“, „Timer: Stichprobe“, „Timer: Langsam“) und der gerade laufende eigene Aufruf
  („RequestAction“ bzw. „MessageSink“) nicht mit. Timer anderer Module mit genau diesen Namen werden
  ebenfalls ausgelassen.
- **Namen in der Statistik:** Skripte erscheinen mit ihrem Pfad im Objektbaum, Modul-Timer als
  „Timer: Name“, direkt ausgeführter Skripttext als „Skripttext: …“ (erste 40 Zeichen).
- **Aktivste Skripte:** Stichproben gibt es nur bei offener Kachel. Sehr kurze Skripte (wenige ms)
  werden selten erfasst. Die Statistik beginnt alle 7 Tage und nach einem Neustart neu.
- **Mehrere Geräte:** Alle offenen Kacheln bekommen dieselben Werte; gemessen wird nur einmal.
- **Windows:** läuft, aber ohne Symcon-CPU (dafür wäre bei jeder Messung PowerShell nötig).
- **Getestet** mit einem Nachbau der Symcon-Funktionen (PHP 8.3) und im Browser (Chrome), inklusive
  cgroup-v1-Dateien. Ein Test in einer echten Symcon-Installation steht noch aus.

## 12. Versionen

| Version | Änderung |
|---|---|
| 1.1.0 | Kompakte Ansicht für das Handy (iPhone): alle Größen über einen Faktor skaliert (Formular „Größe auf dem Handy“), zwei Kennzahl-Karten nebeneinander, Kennzahlen als Liste, Popups mit kleineren Diagrammen |
| 1.0.2 | Schrift wieder als Verweis auf `/user/fonts/` (wie KompressorMonitor) statt eingebettet: behebt den als Text angezeigten Schrift-Code, Kachel beim Öffnen ca. 60 KB statt ca. 470 KB; Abstand oben aus dem Formular gilt sofort |
| 1.0.1 | Platz für Kachelname und ↗ der Visualisierung, eigener Titel optional; eigene Aufrufe nicht mehr in „Aktivste Skripte“; Skripttext lesbar benannt; „1 Kern“ statt „1 Kerne“ |
| 1.0.0 | erste Version nach den Wünschen 0–3 |
