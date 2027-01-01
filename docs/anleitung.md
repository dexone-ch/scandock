# ScanDock einrichten

Du brauchst eine Nextcloud (33 bis 35) mit HTTPS. Schickt der Scanner seine Scans per E-Mail, reicht das. Nur für einen Netzwerkordner kommt ein kleines Hilfsprogramm dazu, der Empfänger.

## App in Nextcloud installieren

Am einfachsten in Nextcloud unter **Apps**. Sonst `scandock.tar.gz` aus den [Releases](https://github.com/dexone-ch/scandock/releases) in den Ordner `apps` der Nextcloud entpacken, dann:

    sudo -u www-data php occ app:enable scandock

Dann **Verwaltungseinstellungen → ScanDock** öffnen und einen Weg wählen. Beide zusammen gehen auch.

## Weg A: Scan per E-Mail, ohne Befehl

Der Scanner schickt seine Scans an ein Postfach, und Nextcloud holt sie dort ab. Dafür reicht die App.

1. **E-Mail-Postfach hinzufügen** wählen und Mailserver (IMAP), Benutzername, Passwort, erlaubte Absender und Zielordner eintragen. ScanDock prüft den Zugang sofort und zeigt **Verbunden**.
2. Am Scanner dieses Postfach als Empfänger eintragen.
3. Den Zielordner in „Dateien“ mit den passenden Personen oder Gruppen teilen.

Gut zu wissen:

- Übernommen werden PDFs und Bilder (JPEG, PNG, TIFF) aus E-Mails, die ab dann eintreffen. Nextcloud schaut bei jedem Lauf der Hintergrundaufgaben nach, meist alle 5 Minuten. Mit **Jetzt abholen** geht es sofort.
- Die Hintergrundaufgaben sollten in den Grundeinstellungen auf **Cron** stehen. Sonst wird nur nachgeschaut, während jemand Nextcloud benutzt.
- Der Nextcloud-Server muss den Mailserver erreichen. Geht das nicht, kann auch ein Empfänger (Weg B) das Postfach abholen.
- Das Postfach wird nur gelesen. E-Mails werden nicht gelöscht, verschoben oder als gelesen markiert.
- Kleine Bilder im Text, zum Beispiel Logos in Signaturen, werden übersprungen.
- Port 993 benutzt TLS, Port 143 STARTTLS. Ohne Verschlüsselung geht es nicht.
- Gmail, iCloud und manche andere Anbieter brauchen ein App-Passwort. Bei einigen muss IMAP zuerst im Konto eingeschaltet werden.
- Absenderadressen lassen sich fälschen. Am besten ein eigenes Postfach nur für Belege benutzen und Anhänge so vorsichtig behandeln wie in jeder E-Mail.

### Microsoft 365 und Outlook.com

Microsoft erlaubt keine Anmeldung mit Passwort. Einmalig ist deshalb eine App-Registrierung nötig:

1. In ScanDock **E-Mail-Postfach hinzufügen**, als Art des Kontos **Microsoft 365 oder Outlook.com** wählen und **Microsoft-Anmeldung einrichten** öffnen. Dort steht die Umleitungs-URI.
2. Im [Microsoft Entra Admin Center](https://entra.microsoft.com) unter **App-Registrierungen → Neue Registrierung** eine App anlegen. Kontotypen: nur die eigene Organisation, oder alle Konten samt persönlichen, wenn auch Outlook.com gebraucht wird. Umleitungs-URI: Typ **Web** mit der Adresse aus Schritt 1.
3. Unter **API-Berechtigungen** bei Office 365 Exchange Online oder Microsoft Graph die delegierte Berechtigung `IMAP.AccessAsUser.All` hinzufügen. Je nach Organisation muss ein Admin zustimmen.
4. Unter **Zertifikate & Geheimnisse** einen geheimen Clientschlüssel anlegen und den **Wert** kopieren. Er läuft nach der gewählten Zeit ab und muss dann in ScanDock ersetzt werden.
5. Anwendungs-ID, Schlüssel und Mandant (Mandanten-ID der Organisation oder `common`) in ScanDock eintragen.
6. Das Postfach speichern. ScanDock leitet zur Anmeldung bei Microsoft weiter und danach zurück.

Für ein freigegebenes Postfach dessen Adresse eintragen und sich mit einem Konto anmelden, das darauf Vollzugriff hat. IMAP muss für das Postfach in Exchange erlaubt sein.

## Weg B: Scan in einen Netzwerkordner

Dafür braucht es im Netz des Scanners einen kleinen Linux-Rechner oder eine VM mit Docker (1 CPU-Kern, 1 GB RAM, Platz für wartende Scans). Das kann auch der Nextcloud-Server sein. Port 445 muss dort frei sein, es darf also kein anderes Samba laufen.

### 1. Empfänger anlegen

Scanner können nicht direkt in Nextcloud speichern. Der Empfänger ist ein kleines Programm, das ihre Scans annimmt und sie an Nextcloud weitergibt. Einer reicht für alle Scanner, die ihn erreichen, auch über VPN.

In Nextcloud **Verwaltungseinstellungen → ScanDock** öffnen, einen Namen eingeben und **Empfänger hinzufügen**. Dann die Datei `compose.yaml` herunterladen. Darin stehen Adresse und Kopplungscode schon. Der Code gilt 15 Minuten.

### 2. Empfänger starten

**Ohne Befehl:** Auf einem NAS oder Server mit einer Container-App, die Compose-Dateien öffnen kann, dort ein neues Projekt aus der heruntergeladenen Datei anlegen und starten.

**Mit Befehl:** Sonst die Datei auf dem Linux-Rechner in einen leeren Ordner legen und dort starten:

    docker compose up -d

Nach etwa einer Minute steht der Empfänger in Nextcloud auf **Verbunden**.

### 3. Eingang anlegen

**Eingang hinzufügen**, Namen und Zielordner wählen. Nextcloud zeigt danach den Zugang für den Scanner. Mit **Zugang anzeigen** siehst du ihn jederzeit wieder. Den Zielordner in „Dateien“ mit den passenden Personen oder Gruppen teilen.

Der Zielordner gehört dem Konto, mit dem du ihn auswählst. Nimm dafür am besten ein Konto, das dauerhaft bleibt.

### 4. Scanner einstellen

| Feld | Wert |
|---|---|
| Protokoll | Windows (SMB) |
| Hostname | IP-Adresse des Rechners mit dem Empfänger, z. B. `192.168.1.20` |
| Ordnerpfad | wie angezeigt, z. B. `Scanner\Buchhaltung` |
| Benutzername | `Scanner` |
| Passwort | wie angezeigt |

Benutzer und Passwort sind für alle Eingänge eines Empfängers gleich.

Bei Canon i-SENSYS lässt sich das im Browser über die IP-Adresse des Geräts im Adressbuch eintragen (Remote UI). Die Feldnamen können je nach Modell abweichen.

Der Empfänger sollte eine feste IP-Adresse haben.

## Aktualisieren

Die App in Nextcloud unter **Apps** aktualisieren. Seit Version 0.5.0 zieht der Empfänger innerhalb weniger Minuten von selbst nach: Er holt das neue Programm aus der App, prüft die Unterschrift und startet es, sobald kein Scan läuft. Klappt etwas nicht, läuft das bisherige Programm weiter.

**Von Hand** ist es nur nötig bei Empfängern vor 0.5.0, oder wenn die Einstellungen länger eine alte Version anzeigen. Dann muss der Container selbst erneuert werden. In der Container-App das Image neu laden und das Projekt neu erstellen, oder im Ordner des Empfängers:

1. In `compose.yaml` als Image `ghcr.io/dexone-ch/scandock-receiver:latest` eintragen und die Zeile `build: .` entfernen, falls vorhanden.
2. `docker compose pull && docker compose up -d` ausführen.

Kopplung, Einstellungen und wartende Scans bleiben, solange das Volume nicht gelöscht wird. Den Container ab und zu so zu erneuern bringt auch Sicherheitsupdates für Samba und das System darin.

## Wenn etwas nicht klappt

| Problem | Lösung |
|---|---|
| Empfänger bleibt auf „Noch nicht verbunden“ | `docker compose logs` ansehen. Bei abgelaufenem Code einen neuen erzeugen, in `compose.yaml` (bei älteren Installationen in `.env`) eintragen, `docker compose up -d` |
| Scanner meldet einen Fehler | IP-Adresse, Benutzer und Passwort prüfen. Der Ordnerpfad muss genau so lauten wie unter „Zugang anzeigen“, also mit `Scanner\` beginnen. Er ist nicht der Pfad des Zielordners in Nextcloud. Nach dem Anlegen eine Minute warten. Der Scanner braucht SMB 2 oder neuer |
| E-Mail-Anhänge kommen nicht an | Beim Postfach steht, was fehlt. Nur E-Mails von erlaubten Absendern zählen, und nur solche, die nach dem Einrichten eingetroffen sind |
| Scan kommt nicht an | Unter „Letzte Scans“ steht der Grund. Der Scan bleibt auf dem Empfänger |
| Dateityp wird nicht unterstützt | Am Scanner PDF einstellen. Abgelehnte Scans liegen im Datenbereich des Empfängers unter `failed` |
| Nur die erste Seite kommt an | Am Scanner eine Datei für alle Seiten einstellen, nicht eine pro Seite |
