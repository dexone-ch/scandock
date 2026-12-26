# ScanDock einrichten

Du brauchst eine Nextcloud (33 bis 35) mit HTTPS und im Netz des Scanners einen kleinen Linux-Rechner oder eine VM mit Docker (1 CPU-Kern, 1 GB RAM, Platz für wartende Scans). Port 445 muss dort frei sein, es darf also kein anderes Samba laufen.

## 1. App in Nextcloud installieren

Am einfachsten in Nextcloud unter **Apps**, sobald ScanDock im App Store ist. Sonst `scandock.tar.gz` aus den [Releases](https://github.com/dexone-ch/scandock/releases) in den Ordner `apps` der Nextcloud entpacken, dann:

    sudo -u www-data php occ app:enable scandock

## 2. Empfänger anlegen

Scanner können nicht direkt in Nextcloud speichern. Der Empfänger ist ein kleines Programm, das ihre Scans annimmt, die Anhänge aus E-Mail-Postfächern holt und alles an Nextcloud weitergibt. Einer reicht für alle Scanner, die ihn erreichen, auch über VPN.

In Nextcloud **Verwaltungseinstellungen → ScanDock** öffnen, einen Namen eingeben und **Empfänger hinzufügen**. Nextcloud zeigt Adresse und Kopplungscode. Der Code gilt 15 Minuten.

## 3. Empfänger starten

Die Datei [compose.yaml](../receiver/compose.yaml) auf dem Linux-Rechner in einen leeren Ordner legen. Daneben eine Datei `.env` anlegen:

    SCANDOCK_URL=https://cloud.example.org
    SCANDOCK_CODE=ABCD-EFGH-JKMN

Starten:

    docker compose up -d

Nach etwa einer Minute steht der Empfänger in Nextcloud auf **Verbunden**.

## 4. Eingang anlegen

**Eingang hinzufügen**, Namen und Zielordner wählen. Nextcloud zeigt danach den Zugang für den Scanner. Mit **Zugang anzeigen** siehst du ihn jederzeit wieder. Den Zielordner in „Dateien“ mit den passenden Personen oder Gruppen teilen.

Der Zielordner gehört dem Konto, mit dem du ihn auswählst. Nimm dafür am besten ein Konto, das dauerhaft bleibt.

## 5. Scanner einstellen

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

## 6. Anhänge aus E-Mails übernehmen (optional)

Unter **Eingänge → E-Mail-Postfach hinzufügen** Mailserver (IMAP), Benutzername, Passwort, erlaubte Absender und Zielordner eintragen. Nach etwa einer Minute steht das Postfach auf **Verbunden**.

- Übernommen werden PDFs und Bilder (JPEG, PNG, TIFF) aus E-Mails, die ab dann eintreffen. Der Empfänger schaut alle zwei Minuten nach.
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

## Wenn etwas nicht klappt

| Problem | Lösung |
|---|---|
| Empfänger bleibt auf „Noch nicht verbunden“ | `docker compose logs` ansehen. Bei abgelaufenem Code einen neuen erzeugen, in `.env` eintragen, `docker compose up -d` |
| Scanner meldet einen Fehler | IP-Adresse, Benutzer und Passwort prüfen. Der Ordnerpfad muss genau so lauten wie unter „Zugang anzeigen“, also mit `Scanner\` beginnen. Er ist nicht der Pfad des Zielordners in Nextcloud. Nach dem Anlegen eine Minute warten. Der Scanner braucht SMB 2 oder neuer |
| Scan kommt nicht an | Unter „Letzte Scans“ steht der Grund. Der Scan bleibt auf dem Empfänger |
| Dateityp wird nicht unterstützt | Am Scanner PDF einstellen. Abgelehnte Scans liegen im Datenbereich des Empfängers unter `failed` |
| Nur die erste Seite kommt an | Am Scanner eine Datei für alle Seiten einstellen, nicht eine pro Seite |
