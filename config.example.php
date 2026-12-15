<?php
/**
 * Konfiguration für den Mautic-MCP-Server.
 * Diese Datei darf NICHT öffentlich abrufbar sein (die .htaccess sperrt sie).
 */
return [
    // Geheimer Zugangsschlüssel für die Connector-URL:
    //   https://mautic.example.com/mcp-mautic/?key=DIESER_SCHLUESSEL
    // Mindestens 32 Zeichen, nur Buchstaben und Ziffern.
    'access_key' => 'BITTE-AENDERN',

    // Adresse deiner Mautic-Installation (ohne /api am Ende)
    'mautic_url' => 'https://mautic.example.com',

    // Mautic-Benutzer für die API (Empfehlung: eigener Benutzer "claude-api")
    'mautic_username' => '',
    'mautic_password' => '',

    // Deine eigene Adresse für Testmails (mautic_send_test_email sendet nur hierhin)
    'test_recipient' => '',

    // E-Mails direkt versenden erlauben? (Einzelversand und Segment-Versand)
    'allow_send' => false,

    // Löschen über die API erlauben?
    'allow_delete' => false,

    // TLS-Zertifikat prüfen
    'verify_ssl' => true,
];
