<?php
/**
 * Mautic MCP-Server (Streamable HTTP, zustandslos)
 *
 * Verbindet KI-Assistenten (MCP-Clients wie Claude, ChatGPT u. a.) über die REST-API mit Mautic.
 * Kein Plugin, kein Composer, kein SSH nötig: eine PHP-Datei auf beliebigem
 * PHP-Webspace (curl + json). Anmeldung an Mautic per HTTP Basic Auth.
 *
 * Version 1.1.1
 */

declare(strict_types=1);

if (!function_exists('array_is_list')) {
    function array_is_list(array $a): bool
    {
        return $a === [] || array_keys($a) === range(0, count($a) - 1);
    }
}

const SERVER_NAME    = 'mautic';
const SERVER_VERSION = '1.1.1';
const PROTOCOL_VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05'];

@set_time_limit(180);
error_reporting(E_ALL);
ini_set('display_errors', '0');

$CFG = require __DIR__ . '/config.php';

/* ------------------------------------------------------------------------- */
/* HTTP- und MCP-Ebene                                                       */
/* ------------------------------------------------------------------------- */

function http_json(int $status, $payload): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function request_key(): string
{
    if (isset($_GET['key'])) {
        return (string)$_GET['key'];
    }
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if (stripos($auth, 'Bearer ') === 0) {
        return trim(substr($auth, 7));
    }
    return '';
}

function main(array $cfg): void
{
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if ($method === 'OPTIONS') {
        header('Allow: POST, OPTIONS');
        http_response_code(204);
        exit;
    }
    $key = (string)($cfg['access_key'] ?? '');
    if (strlen($key) < 32 || $key === 'BITTE-AENDERN') {
        http_json(500, ['error' => 'Server nicht konfiguriert: access_key in config.php setzen (mind. 32 Zeichen).']);
    }
    // 403 statt 401, damit Clients keinen OAuth-Ablauf starten.
    if (!hash_equals($key, request_key())) {
        http_json(403, ['error' => 'Zugriff verweigert.']);
    }
    if ($method !== 'POST') {
        header('Allow: POST, OPTIONS');
        http_json(405, ['error' => 'Nur POST wird unterstützt (Streamable HTTP ohne SSE).']);
    }

    $msg = json_decode(file_get_contents('php://input') ?: '', true);
    if (!is_array($msg)) {
        http_json(400, rpc_error(null, -32700, 'Parse error'));
    }
    $isBatch = array_is_list($msg) && $msg !== [];
    $responses = [];
    foreach ($isBatch ? $msg : [$msg] as $m) {
        $r = is_array($m) ? handle_message($m, $cfg) : rpc_error(null, -32600, 'Invalid Request');
        if ($r !== null) {
            $responses[] = $r;
        }
    }
    if ($responses === []) {
        http_response_code(202);
        exit;
    }
    http_json(200, $isBatch ? $responses : $responses[0]);
}

function rpc_error($id, int $code, string $message): array
{
    return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
}

function rpc_result($id, $result): array
{
    return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
}

function handle_message(array $m, array $cfg): ?array
{
    $id = $m['id'] ?? null;
    $method = $m['method'] ?? null;
    $params = $m['params'] ?? [];
    if (!is_string($method) || !array_key_exists('id', $m)) {
        return null; // Benachrichtigungen und Antworten des Clients
    }

    switch ($method) {
        case 'initialize':
            $requested = (string)($params['protocolVersion'] ?? '');
            return rpc_result($id, [
                'protocolVersion' => in_array($requested, PROTOCOL_VERSIONS, true) ? $requested : PROTOCOL_VERSIONS[0],
                'capabilities' => ['tools' => ['listChanged' => false]],
                'serverInfo' => ['name' => SERVER_NAME, 'title' => 'Mautic', 'version' => SERVER_VERSION],
                'instructions' => server_instructions(),
            ]);
        case 'ping':
            return rpc_result($id, new stdClass());
        case 'tools/list':
            $tools = [];
            foreach (tool_registry($cfg) as $name => $t) {
                $tools[] = [
                    'name' => $name,
                    'title' => $t['title'],
                    'description' => $t['description'],
                    'inputSchema' => $t['schema'],
                    'annotations' => $t['annotations'] + ['title' => $t['title']],
                ];
            }
            return rpc_result($id, ['tools' => $tools]);
        case 'tools/call':
            $name = (string)($params['name'] ?? '');
            $args = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];
            $registry = tool_registry($cfg);
            if (!isset($registry[$name])) {
                return rpc_error($id, -32602, "Unbekanntes Tool: $name");
            }
            try {
                $data = ($registry[$name]['handler'])(new MauticClient($cfg), $args);
                $text = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                if (strlen($text) > 400000) {
                    $text = substr($text, 0, 400000) . "\n… (gekürzt, bitte mit limit/search eingrenzen)";
                }
                return rpc_result($id, ['content' => [['type' => 'text', 'text' => $text]], 'isError' => false]);
            } catch (Throwable $e) {
                return rpc_result($id, ['content' => [['type' => 'text', 'text' => 'Fehler: ' . $e->getMessage()]], 'isError' => true]);
            }
        case 'resources/list':
            return rpc_result($id, ['resources' => []]);
        case 'prompts/list':
            return rpc_result($id, ['prompts' => []]);
        default:
            return rpc_error($id, -32601, "Method not found: $method");
    }
}

function server_instructions(): string
{
    return <<<TXT
Zugriff auf Mautic (Marketing-Automation). Für einen Überblick zuerst mautic_overview aufrufen.
Kontaktsuche nutzt die Mautic-Suchsyntax, z. B. "email:*@gmail.com", "segment:newsletter", "tag:kunde", "is:anonymous", "!is:anonymous", oder einfach einen Namen.
E-Mails werden standardmäßig als unveröffentlichte Entwürfe angelegt. Versenden, Kontakte in Kampagnen aufnehmen und Kontakte in Segmente aufnehmen kann sofort E-Mails auslösen:
fasse solche Aktionen vorher zusammen und lass sie dir ausdrücklich bestätigen.
Neue E-Mails im Markendesign: eine passende vorhandene E-Mail mit mautic_duplicate_email kopieren und dann Texte im HTML ersetzen. Zur Kontrolle mautic_send_test_email (geht nur an die eigene Testadresse) oder den Vorschau-Link nutzen.
Kampagnen mit Ablauf baut mautic_build_campaign, immer unveröffentlicht; veröffentlicht wird im Mautic-Builder nach Sichtprüfung.
Für alles, wofür es kein eigenes Tool gibt, steht mautic_api zur Verfügung (REST-API v1 unter /api/, Mautic 7 zusätzlich API v2 unter /api/v2/).
TXT;
}

/* ------------------------------------------------------------------------- */
/* Mautic-REST-Client                                                        */
/* ------------------------------------------------------------------------- */

final class MauticError extends RuntimeException {}

final class MauticClient
{
    private array $cfg;

    public function __construct(array $cfg)
    {
        $this->cfg = $cfg;
        if (($cfg['mautic_username'] ?? '') === '') {
            throw new RuntimeException('mautic_username/mautic_password sind in config.php nicht gesetzt.');
        }
    }

    public function cfg(string $k, $default = null)
    {
        return $this->cfg[$k] ?? $default;
    }

    public function request(string $method, string $path, array $query = [], $body = null)
    {
        $method = strtoupper($method);
        if (!preg_match('#^/api/[A-Za-z0-9_\-/.]*$#', $path) || strpos($path, '..') !== false) {
            throw new InvalidArgumentException("Ungültiger API-Pfad: $path");
        }
        $url = rtrim((string)$this->cfg['mautic_url'], '/') . $path;
        if ($query) {
            $url .= '?' . http_build_query($query);
        }
        $ch = curl_init($url);
        $headers = [strpos($path, '/api/v2/') === 0 ? 'Accept: application/ld+json, application/json' : 'Accept: application/json'];
        $opts = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 120,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
            CURLOPT_USERPWD => $this->cfg['mautic_username'] . ':' . $this->cfg['mautic_password'],
            CURLOPT_SSL_VERIFYPEER => (bool)($this->cfg['verify_ssl'] ?? true),
            CURLOPT_SSL_VERIFYHOST => ($this->cfg['verify_ssl'] ?? true) ? 2 : 0,
        ];
        if ($body !== null && $method !== 'GET') {
            $headers[] = strpos($path, '/api/v2/') === 0 ? 'Content-Type: application/ld+json' : 'Content-Type: application/json';
            $opts[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } elseif ($method === 'POST') {
            $opts[CURLOPT_POSTFIELDS] = '';
        }
        $opts[CURLOPT_HTTPHEADER] = $headers;
        curl_setopt_array($ch, $opts);
        $res = curl_exec($ch);
        $err = curl_error($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($res === false) {
            throw new MauticError('Mautic nicht erreichbar: ' . $err);
        }
        $data = json_decode((string)$res, true);
        if ($code >= 400 || (is_array($data) && isset($data['errors']) && $data['errors'])) {
            $msg = '';
            if (is_array($data) && isset($data['errors'])) {
                $msgs = [];
                foreach ((array)$data['errors'] as $e) {
                    $msgs[] = is_array($e) ? ($e['message'] ?? json_encode($e)) : (string)$e;
                }
                $msg = implode('; ', $msgs);
            }
            if ($msg === '') {
                $msg = mb_substr(trim(strip_tags((string)$res)), 0, 300);
            }
            if ($code === 401) {
                $msg .= ' (Benutzername/Passwort falsch oder "HTTP Basic Auth" in den API-Einstellungen nicht aktiviert)';
            }
            throw new MauticError("Mautic-API $method $path → HTTP $code: $msg");
        }
        return $data ?? (string)$res;
    }

    public function get(string $path, array $query = [])
    {
        return $this->request('GET', $path, $query);
    }
}

/* ------------------------------------------------------------------------- */
/* Aufbereitung                                                              */
/* ------------------------------------------------------------------------- */

/** Mautic liefert Listen als {id: {...}}; in eine Liste umwandeln. */
function as_list($map): array
{
    if (!is_array($map)) {
        return [];
    }
    return array_values($map);
}

function pick(array $row, array $keys): array
{
    $out = [];
    foreach ($keys as $k) {
        if (array_key_exists($k, $row)) {
            $out[$k] = $row[$k];
        }
    }
    return $out;
}

/** Kontakt auf das Wesentliche reduzieren (Mautic-Kontakte sind sehr groß). */
function slim_contact(array $c): array
{
    $fields = [];
    foreach (($c['fields']['all'] ?? []) as $k => $v) {
        if ($v !== null && $v !== '' && $k !== 'id') {
            $fields[$k] = $v;
        }
    }
    $tags = [];
    foreach (($c['tags'] ?? []) as $t) {
        $tags[] = is_array($t) ? ($t['tag'] ?? '') : (string)$t;
    }
    return [
        'id' => $c['id'] ?? null,
        'points' => $c['points'] ?? null,
        'stage' => $c['stage']['name'] ?? null,
        'owner' => isset($c['owner']) && is_array($c['owner']) ? trim(($c['owner']['firstName'] ?? '') . ' ' . ($c['owner']['lastName'] ?? '')) : null,
        'dateAdded' => $c['dateAdded'] ?? null,
        'lastActive' => $c['lastActive'] ?? null,
        'tags' => $tags,
        'fields' => $fields,
    ];
}

function slim_email(array $e): array
{
    $out = pick($e, ['id', 'name', 'subject', 'emailType', 'isPublished', 'publishUp', 'publishDown', 'language',
        'sentCount', 'readCount', 'variantSentCount', 'variantReadCount', 'dateAdded', 'dateModified', 'fromName', 'fromAddress']);
    if (isset($e['category']['title'])) {
        $out['category'] = $e['category']['title'];
    }
    if (!empty($e['lists'])) {
        $out['segments'] = array_map(fn($l) => is_array($l) ? pick($l, ['id', 'name', 'alias']) : ['id' => (int)$l], as_list($e['lists']));
    }
    if (!empty($e['sentCount'])) {
        $out['openRatePercent'] = round(($e['readCount'] ?? 0) / $e['sentCount'] * 100, 2);
    }
    return $out;
}

function list_params(array $a, int $defaultLimit = 30): array
{
    $q = ['limit' => min(max((int)($a['limit'] ?? $defaultLimit), 1), 200), 'start' => max((int)($a['start'] ?? 0), 0)];
    foreach (['search', 'orderBy', 'orderByDir'] as $k) {
        if (!empty($a[$k])) {
            $q[$k] = (string)$a[$k];
        }
    }
    if (!empty($a['publishedOnly'])) {
        $q['publishedOnly'] = 1;
    }
    return $q;
}

/** Anzahl von Zeilen in einer Statistiktabelle (z. B. Klicks einer E-Mail). */
function stats_count(MauticClient $c, string $table, array $where): ?int
{
    try {
        $r = $c->get('/api/stats/' . $table, ['limit' => 1, 'where' => $where]);
        return isset($r['total']) ? (int)$r['total'] : null;
    } catch (Throwable $e) {
        return null;
    }
}

function where_eq(string $col, $val): array
{
    return ['col' => $col, 'expr' => 'eq', 'val' => $val];
}

/* ------------------------------------------------------------------------- */
/* Erweiterte Funktionen                                                     */
/* ------------------------------------------------------------------------- */

const CREATE_RESOURCES = [
    'fields/contact', 'fields/company', 'points', 'points/triggers', 'points/groups',
    'stages', 'companies', 'tags', 'categories',
];

function email_preview_url(MauticClient $c, int $id): string
{
    return rtrim((string)$c->cfg('mautic_url'), '/') . '/email/preview/' . $id;
}

/**
 * Wandelt die vereinfachte Schrittliste in das Kampagnenformat der Mautic-API um
 * (events + canvasSettings mit Knoten und Verbindungen).
 */
function build_campaign_body(array $a): array
{
    $steps = array_values((array)($a['steps'] ?? []));
    if (!$steps) {
        throw new InvalidArgumentException('steps darf nicht leer sein');
    }
    $segments = array_map('intval', (array)($a['segmentIds'] ?? []));
    $forms = array_map('intval', (array)($a['formIds'] ?? []));
    if (!$segments && !$forms) {
        throw new InvalidArgumentException('Bitte segmentIds oder formIds als Einstieg angeben.');
    }

    $byKey = [];
    foreach ($steps as $s) {
        $k = (string)($s['key'] ?? '');
        if ($k === '' || !preg_match('/^[A-Za-z0-9_]+$/', $k)) {
            throw new InvalidArgumentException('Jeder Schritt braucht einen key aus Buchstaben/Ziffern.');
        }
        if (isset($byKey[$k])) {
            throw new InvalidArgumentException("key $k kommt doppelt vor");
        }
        if (!in_array($s['eventType'] ?? '', ['action', 'decision', 'condition'], true)) {
            throw new InvalidArgumentException("Schritt $k: eventType muss action, decision oder condition sein");
        }
        $byKey[$k] = $s;
    }

    // Tiefe und Reihenfolge bestimmen, Zyklen und unbekannte Eltern abfangen
    $depth = [];
    $resolve = function (string $k, array $seen = []) use (&$resolve, &$depth, $byKey): int {
        if (isset($depth[$k])) {
            return $depth[$k];
        }
        if (isset($seen[$k])) {
            throw new InvalidArgumentException("Zyklus im Ablauf bei $k");
        }
        $p = (string)($byKey[$k]['parent'] ?? '');
        if ($p === '') {
            return $depth[$k] = 0;
        }
        if (!isset($byKey[$p])) {
            throw new InvalidArgumentException("Schritt $k: parent $p gibt es nicht");
        }
        $seen[$k] = true;
        return $depth[$k] = $resolve($p, $seen) + 1;
    };
    foreach (array_keys($byKey) as $k) {
        $resolve($k);
    }

    $unitMap = ['minutes' => 'i', 'hours' => 'h', 'days' => 'd', 'months' => 'm', 'years' => 'y'];
    $events = [];
    $nodes = [];
    $connections = [];
    $perLevel = [];

    if ($segments) {
        $nodes[] = ['id' => 'lists', 'positionX' => '400', 'positionY' => '50'];
    }
    if ($forms) {
        $nodes[] = ['id' => 'forms', 'positionX' => $segments ? '700' : '400', 'positionY' => '50'];
    }

    foreach ($byKey as $k => $s) {
        $id = 'new' . $k;
        $p = (string)($s['parent'] ?? '');
        $parentType = $p !== '' ? $byKey[$p]['eventType'] : null;
        $path = null;
        if ($parentType === 'decision' || $parentType === 'condition') {
            $path = ($s['path'] ?? 'yes') === 'no' ? 'no' : 'yes';
        }

        $mode = 'immediate';
        $interval = 0;
        $unit = 'd';
        $date = null;
        if (!empty($s['date'])) {
            $mode = 'date';
            $date = (string)$s['date'];
        } elseif (!empty($s['delay']['amount'])) {
            $mode = 'interval';
            $interval = (int)$s['delay']['amount'];
            $unit = $unitMap[$s['delay']['unit'] ?? 'days'] ?? 'd';
        }

        $ev = [
            'id' => $id,
            'name' => (string)$s['name'],
            'type' => (string)$s['type'],
            'eventType' => (string)$s['eventType'],
            'order' => $depth[$k] + 1,
            'properties' => (object)((array)($s['properties'] ?? [])),
            'triggerMode' => $mode,
            'triggerInterval' => $interval,
            'triggerIntervalUnit' => $unit,
            'decisionPath' => $path,
            'parent' => $p !== '' ? 'new' . $p : null,
            'anchor' => $p === '' ? 'leadsource' : ($path ?? 'bottom'),
        ];
        if ($date !== null) {
            $ev['triggerDate'] = $date;
        }
        $events[] = $ev;

        $lvl = $depth[$k];
        $idx = $perLevel[$lvl] = ($perLevel[$lvl] ?? -1) + 1;
        $nodes[] = ['id' => $id, 'positionX' => (string)(150 + $idx * 260), 'positionY' => (string)(200 + $lvl * 160)];

        if ($p === '') {
            if ($segments) {
                $connections[] = ['sourceId' => 'lists', 'targetId' => $id, 'anchors' => ['source' => 'leadsource', 'target' => 'top']];
            }
            if ($forms) {
                $connections[] = ['sourceId' => 'forms', 'targetId' => $id, 'anchors' => ['source' => 'leadsource', 'target' => 'top']];
            }
        } else {
            $connections[] = ['sourceId' => 'new' . $p, 'targetId' => $id, 'anchors' => ['source' => $path ?? 'bottom', 'target' => 'top']];
        }
    }

    $body = [
        'name' => (string)$a['name'],
        'isPublished' => false,
        'events' => $events,
        'canvasSettings' => ['nodes' => $nodes, 'connections' => $connections],
    ];
    if (!empty($a['description'])) {
        $body['description'] = (string)$a['description'];
    }
    if (isset($a['allowRestart'])) {
        $body['allowRestart'] = (bool)$a['allowRestart'];
    }
    if ($segments) {
        $body['lists'] = array_map(fn($i) => ['id' => $i], $segments);
    }
    if ($forms) {
        $body['forms'] = array_map(fn($i) => ['id' => $i], $forms);
    }
    return $body;
}

/* ------------------------------------------------------------------------- */
/* Tools                                                                     */
/* ------------------------------------------------------------------------- */

function p_int(string $d): array { return ['type' => 'integer', 'description' => $d]; }
function p_str(string $d, ?array $enum = null): array
{
    $p = ['type' => 'string', 'description' => $d];
    if ($enum) {
        $p['enum'] = $enum;
    }
    return $p;
}
function p_bool(string $d): array { return ['type' => 'boolean', 'description' => $d]; }
function p_obj(string $d): array { return ['type' => 'object', 'description' => $d, 'additionalProperties' => true]; }
function p_arr(string $d, array $items): array { return ['type' => 'array', 'description' => $d, 'items' => $items]; }
function obj(array $props, array $required = []): array
{
    $s = ['type' => 'object', 'properties' => $props ?: new stdClass()];
    if ($required) {
        $s['required'] = $required;
    }
    return $s;
}

const RO   = ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false];
const WR   = ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => false];
const UPD  = ['readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => true, 'openWorldHint' => false];
const SEND = ['readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => false, 'openWorldHint' => true];

const LIST_RESOURCES = [
    'segments', 'emails', 'campaigns', 'forms', 'companies', 'tags', 'pages', 'assets', 'stages', 'points',
    'points/triggers', 'notes', 'categories', 'reports', 'users', 'dynamiccontents', 'focus', 'smses',
    'messages', 'webhooks', 'fields/contact', 'fields/company',
];

function list_common_props(): array
{
    return [
        'search' => p_str('Suchbegriff (Mautic-Suchsyntax)'),
        'limit' => p_int('Anzahl (Standard 30, max. 200)'),
        'start' => p_int('Versatz für Blättern'),
        'orderBy' => p_str('Sortierfeld, z. B. id, dateAdded, name'),
        'orderByDir' => p_str('asc oder desc', ['asc', 'desc']),
        'publishedOnly' => p_bool('Nur veröffentlichte Einträge'),
    ];
}

function tool_registry(array $cfg): array
{
    static $reg = null;
    if ($reg !== null) {
        return $reg;
    }

    $reg = [
        /* ---------- Überblick ---------- */
        'mautic_overview' => [
            'title' => 'Überblick über Mautic',
            'description' => 'Anzahl der Kontakte, alle Segmente, Kampagnen, Formulare und die zuletzt geänderten E-Mails mit Versand- und Öffnungszahlen. Guter Einstieg, um IDs zu finden.',
            'schema' => obj(['emailLimit' => p_int('Wie viele E-Mails (Standard 25)')]),
            'annotations' => RO,
            'handler' => function (MauticClient $c, array $a) {
                $contacts = $c->get('/api/contacts', ['limit' => 1, 'minimal' => 1]);
                $known = $c->get('/api/contacts', ['limit' => 1, 'minimal' => 1, 'search' => '!is:anonymous']);
                $segments = $c->get('/api/segments', ['limit' => 200]);
                $campaigns = $c->get('/api/campaigns', ['limit' => 200]);
                $forms = $c->get('/api/forms', ['limit' => 200]);
                $emails = $c->get('/api/emails', ['limit' => (int)($a['emailLimit'] ?? 25), 'orderBy' => 'dateModified', 'orderByDir' => 'desc']);
                return [
                    'contactsTotal' => (int)($contacts['total'] ?? 0),
                    'contactsIdentified' => (int)($known['total'] ?? 0),
                    'segments' => array_map(fn($s) => pick($s, ['id', 'name', 'alias', 'isPublished', 'isGlobal']), as_list($segments['lists'] ?? [])),
                    'campaigns' => array_map(fn($s) => pick($s, ['id', 'name', 'isPublished', 'publishUp', 'publishDown']), as_list($campaigns['campaigns'] ?? [])),
                    'forms' => array_map(fn($s) => pick($s, ['id', 'name', 'alias', 'isPublished', 'submissionCount']), as_list($forms['forms'] ?? [])),
                    'emailsTotal' => (int)($emails['total'] ?? 0),
                    'recentEmails' => array_map('slim_email', as_list($emails['emails'] ?? [])),
                ];
            },
        ],

        /* ---------- Kontakte ---------- */
        'mautic_search_contacts' => [
            'title' => 'Kontakte suchen',
            'description' => 'Sucht Kontakte. Beispiele für search: "max mustermann", "email:*@gmail.com", "segment:newsletter", "tag:kunde", "!is:anonymous", "company:Firma", "stage:Lead". Liefert kompakte Datensätze und die Gesamtzahl.',
            'schema' => obj(list_common_props()),
            'annotations' => RO,
            'handler' => function (MauticClient $c, array $a) {
                $q = list_params($a);
                $q['orderBy'] = $q['orderBy'] ?? 'last_active';
                $q['orderByDir'] = $q['orderByDir'] ?? 'desc';
                $r = $c->get('/api/contacts', $q);
                return ['total' => (int)($r['total'] ?? 0), 'contacts' => array_map('slim_contact', as_list($r['contacts'] ?? []))];
            },
        ],

        'mautic_get_contact' => [
            'title' => 'Kontakt abrufen',
            'description' => 'Ein Kontakt mit allen gefüllten Feldern, Tags, Punkten, Segmenten und Kampagnen; optional mit Aktivitätsverlauf (Öffnungen, Klicks, Seitenbesuche, Formulare).',
            'schema' => obj([
                'contactId' => p_int('Kontakt-ID'),
                'includeActivity' => p_bool('Aktivitätsverlauf mitliefern (Standard: true)'),
                'activityLimit' => p_int('Anzahl Aktivitäten (Standard 30)'),
            ], ['contactId']),
            'annotations' => RO,
            'handler' => function (MauticClient $c, array $a) {
                $id = (int)$a['contactId'];
                $r = $c->get("/api/contacts/$id");
                $out = slim_contact($r['contact'] ?? []);
                try {
                    $out['segments'] = array_map(fn($s) => pick($s, ['id', 'name', 'alias']), as_list($c->get("/api/contacts/$id/segments")['lists'] ?? []));
                } catch (Throwable $e) {
                }
                try {
                    $out['campaigns'] = array_map(fn($s) => pick($s, ['id', 'name', 'dateAdded']), as_list($c->get("/api/contacts/$id/campaigns")['campaigns'] ?? []));
                } catch (Throwable $e) {
                }
                if ($a['includeActivity'] ?? true) {
                    try {
                        $act = $c->get("/api/contacts/$id/activity", ['limit' => (int)($a['activityLimit'] ?? 30)]);
                        $out['activity'] = array_map(
                            fn($e) => pick((array)$e, ['event', 'eventLabel', 'eventType', 'timestamp']),
                            as_list($act['events'] ?? [])
                        );
                    } catch (Throwable $e) {
                        $out['activity'] = 'nicht verfügbar: ' . $e->getMessage();
                    }
                }
                return $out;
            },
        ],

        'mautic_create_contact' => [
            'title' => 'Kontakt anlegen oder aktualisieren',
            'description' => 'Legt einen Kontakt an. Existiert die E-Mail-Adresse schon, aktualisiert Mautic den vorhandenen Kontakt. Felder per Alias, z. B. {"email":"…","firstname":"…","lastname":"…","company":"…","tags":["kunde","usedom"]}.',
            'schema' => obj(['fields' => p_obj('Feldwerte nach Feld-Alias; tags als Liste; points als Zahl')], ['fields']),
            'annotations' => WR,
            'handler' => function (MauticClient $c, array $a) {
                $r = $c->request('POST', '/api/contacts/new', [], (array)$a['fields']);
                return ['ok' => true, 'contact' => slim_contact($r['contact'] ?? [])];
            },
        ],

        'mautic_update_contact' => [
            'title' => 'Kontakt ändern',
            'description' => 'Ändert einzelne Felder eines Kontakts. Nicht angegebene Felder bleiben unverändert. Tags hinzufügen mit "tags":["neu"], entfernen mit "tags":["-alt"].',
            'schema' => obj([
                'contactId' => p_int('Kontakt-ID'),
                'fields' => p_obj('Zu ändernde Felder nach Alias'),
            ], ['contactId', 'fields']),
            'annotations' => UPD,
            'handler' => function (MauticClient $c, array $a) {
                $id = (int)$a['contactId'];
                $r = $c->request('PATCH', "/api/contacts/$id/edit", [], (array)$a['fields']);
                return ['ok' => true, 'contact' => slim_contact($r['contact'] ?? [])];
            },
        ],

        'mautic_add_note' => [
            'title' => 'Notiz zu Kontakt hinzufügen',
            'description' => 'Hängt eine Notiz an einen Kontakt an.',
            'schema' => obj([
                'contactId' => p_int('Kontakt-ID'),
                'text' => p_str('Text der Notiz'),
                'type' => p_str('Art', ['general', 'email', 'call', 'meeting']),
            ], ['contactId', 'text']),
            'annotations' => WR,
            'handler' => fn(MauticClient $c, array $a) => ['ok' => true, 'note' => $c->request('POST', '/api/notes/new', [], [
                'lead' => (int)$a['contactId'], 'text' => (string)$a['text'], 'type' => (string)($a['type'] ?? 'general'),
            ])['note'] ?? null],
        ],

        'mautic_change_points' => [
            'title' => 'Punkte eines Kontakts ändern',
            'description' => 'Erhöht oder verringert die Punktzahl (Lead Scoring) eines Kontakts. Achtung: Punkte-Trigger können dadurch Aktionen auslösen.',
            'schema' => obj([
                'contactId' => p_int('Kontakt-ID'),
                'delta' => p_int('Änderung, z. B. 10 oder -5'),
                'reason' => p_str('Grund (erscheint im Verlauf)'),
            ], ['contactId', 'delta']),
            'annotations' => WR,
            'handler' => function (MauticClient $c, array $a) {
                $d = (int)$a['delta'];
                $op = $d >= 0 ? 'plus' : 'minus';
                $body = isset($a['reason']) ? ['eventName' => (string)$a['reason'], 'actionName' => 'KI-Assistent'] : null;
                $c->request('POST', '/api/contacts/' . (int)$a['contactId'] . "/points/$op/" . abs($d), [], $body);
                return ['ok' => true];
            },
        ],

        /* ---------- Listen & Einzelabruf (alle Bereiche) ---------- */
        'mautic_list' => [
            'title' => 'Einträge eines Bereichs auflisten',
            'description' => 'Listet Einträge eines Mautic-Bereichs: ' . implode(', ', LIST_RESOURCES) . '.',
            'schema' => obj(['resource' => p_str('Bereich', LIST_RESOURCES)] + list_common_props(), ['resource']),
            'annotations' => RO,
            'handler' => function (MauticClient $c, array $a) {
                $res = (string)$a['resource'];
                if (!in_array($res, LIST_RESOURCES, true)) {
                    throw new InvalidArgumentException("Unbekannter Bereich $res");
                }
                $r = $c->get('/api/' . $res, list_params($a));
                $out = ['total' => $r['total'] ?? null];
                foreach ($r as $k => $v) {
                    if ($k !== 'total' && is_array($v)) {
                        $items = as_list($v);
                        if ($res === 'emails') {
                            $items = array_map('slim_email', $items);
                        } else {
                            // große HTML-/Ablauffelder in Listen weglassen
                            $items = array_map(function ($i) {
                                if (!is_array($i)) {
                                    return $i;
                                }
                                unset($i['customHtml'], $i['content'], $i['plainText'], $i['events'], $i['canvasSettings'], $i['fields'], $i['actions'], $i['filters']);
                                return $i;
                            }, $items);
                        }
                        $out['items'] = $items;
                    }
                }
                return $out;
            },
        ],

        'mautic_get' => [
            'title' => 'Einzelnen Eintrag abrufen',
            'description' => 'Ruft einen Eintrag vollständig ab, z. B. eine E-Mail mit HTML, eine Kampagne mit allen Schritten, ein Segment mit Filtern, ein Formular mit Feldern.',
            'schema' => obj([
                'resource' => p_str('Bereich', array_values(array_filter(LIST_RESOURCES, fn($r) => strpos($r, 'fields/') !== 0))),
                'id' => p_int('ID'),
            ], ['resource', 'id']),
            'annotations' => RO,
            'handler' => fn(MauticClient $c, array $a) => $c->get('/api/' . $a['resource'] . '/' . (int)$a['id']),
        ],

        /* ---------- Auswertung ---------- */
        'mautic_email_report' => [
            'title' => 'E-Mail-Auswertung',
            'description' => 'Kennzahlen zu E-Mails: gesendet, geöffnet, Öffnungsrate, Klicks, Abmeldungen und Bounces. Ohne emailId werden die zuletzt geänderten E-Mails ausgewertet.',
            'schema' => obj([
                'emailId' => p_int('Eine bestimmte E-Mail (optional)'),
                'limit' => p_int('Anzahl E-Mails ohne emailId (Standard 10, max. 30)'),
            ]),
            'annotations' => RO,
            'handler' => function (MauticClient $c, array $a) {
                if (!empty($a['emailId'])) {
                    $emails = [$c->get('/api/emails/' . (int)$a['emailId'])['email'] ?? []];
                } else {
                    $r = $c->get('/api/emails', ['limit' => min((int)($a['limit'] ?? 10), 30), 'orderBy' => 'dateModified', 'orderByDir' => 'desc']);
                    $emails = as_list($r['emails'] ?? []);
                }
                $out = [];
                foreach ($emails as $e) {
                    $row = slim_email($e);
                    $eid = (int)($e['id'] ?? 0);
                    $row['clicks'] = stats_count($c, 'page_hits', [where_eq('email_id', $eid)]);
                    $row['unsubscribes'] = stats_count($c, 'lead_donotcontact', [where_eq('channel', 'email'), where_eq('channel_id', $eid), where_eq('reason', 1)]);
                    $row['bounces'] = stats_count($c, 'lead_donotcontact', [where_eq('channel', 'email'), where_eq('channel_id', $eid), where_eq('reason', 2)]);
                    if (!empty($row['sentCount']) && $row['clicks'] !== null) {
                        $row['clickRatePercent'] = round($row['clicks'] / $row['sentCount'] * 100, 2);
                    }
                    $out[] = $row;
                }
                return $out;
            },
        ],

        'mautic_campaign_contacts' => [
            'title' => 'Kontakte einer Kampagne',
            'description' => 'Listet die Kontakte, die in einer Kampagne sind.',
            'schema' => obj(['campaignId' => p_int('Kampagnen-ID'), 'limit' => p_int('Anzahl (Standard 50)'), 'start' => p_int('Versatz')], ['campaignId']),
            'annotations' => RO,
            'handler' => fn(MauticClient $c, array $a) => $c->get('/api/campaigns/' . (int)$a['campaignId'] . '/contacts', ['limit' => (int)($a['limit'] ?? 50), 'start' => (int)($a['start'] ?? 0)]),
        ],

        'mautic_form_submissions' => [
            'title' => 'Formular-Einsendungen',
            'description' => 'Listet die Einsendungen eines Formulars mit den eingegebenen Werten.',
            'schema' => obj(['formId' => p_int('Formular-ID'), 'limit' => p_int('Anzahl (Standard 30)'), 'start' => p_int('Versatz')], ['formId']),
            'annotations' => RO,
            'handler' => function (MauticClient $c, array $a) {
                $r = $c->get('/api/forms/' . (int)$a['formId'] . '/submissions', ['limit' => (int)($a['limit'] ?? 30), 'start' => (int)($a['start'] ?? 0), 'orderBy' => 's.date_submitted', 'orderByDir' => 'desc']);
                return [
                    'total' => $r['total'] ?? null,
                    'submissions' => array_map(fn($s) => [
                        'id' => $s['id'] ?? null,
                        'dateSubmitted' => $s['dateSubmitted'] ?? null,
                        'contactId' => $s['lead']['id'] ?? null,
                        'page' => $s['page']['title'] ?? ($s['referer'] ?? null),
                        'results' => $s['results'] ?? null,
                    ], as_list($r['submissions'] ?? [])),
                ];
            },
        ],

        'mautic_stats' => [
            'title' => 'Rohdaten aus Statistiktabellen',
            'description' => 'Liest Zeilen aus Mautic-Statistiktabellen, z. B. email_stats (Versand/Öffnung je Kontakt), page_hits (Seitenaufrufe und Klicks), form_submissions, campaign_lead_event_log, lead_points_change_log, lead_donotcontact. Ohne table: Liste aller Tabellen. Filter: where = [{"col":"email_id","expr":"eq","val":5}], expr z. B. eq, neq, gt, gte, lt, lte, like, in.',
            'schema' => obj([
                'table' => p_str('Tabellenname (leer = Tabellen auflisten)'),
                'where' => p_arr('Filter', obj(['col' => p_str('Spalte'), 'expr' => p_str('Vergleich'), 'val' => ['description' => 'Wert']], ['col', 'expr'])),
                'limit' => p_int('Anzahl (Standard 100, max. 500)'),
                'start' => p_int('Versatz'),
                'orderBy' => p_str('Sortierspalte'),
                'orderByDir' => p_str('asc oder desc', ['asc', 'desc']),
            ]),
            'annotations' => RO,
            'handler' => function (MauticClient $c, array $a) {
                if (empty($a['table'])) {
                    return $c->get('/api/stats');
                }
                if (!preg_match('/^[a-z0-9_]+$/i', (string)$a['table'])) {
                    throw new InvalidArgumentException('Ungültiger Tabellenname');
                }
                $q = ['limit' => min((int)($a['limit'] ?? 100), 500), 'start' => (int)($a['start'] ?? 0)];
                if (!empty($a['where'])) {
                    $q['where'] = array_values((array)$a['where']);
                }
                if (!empty($a['orderBy'])) {
                    $q['order'] = [['col' => (string)$a['orderBy'], 'dir' => strtoupper((string)($a['orderByDir'] ?? 'desc'))]];
                }
                return $c->get('/api/stats/' . $a['table'], $q);
            },
        ],

        'mautic_run_report' => [
            'title' => 'Bericht ausführen',
            'description' => 'Führt einen in Mautic gespeicherten Bericht aus (IDs über mautic_list resource=reports).',
            'schema' => obj([
                'reportId' => p_int('Bericht-ID'),
                'dateFrom' => p_str('Von YYYY-MM-DD'),
                'dateTo' => p_str('Bis YYYY-MM-DD'),
                'limit' => p_int('Zeilen pro Seite (Standard 100)'),
                'page' => p_int('Seite (Standard 1)'),
            ], ['reportId']),
            'annotations' => RO,
            'handler' => function (MauticClient $c, array $a) {
                $q = ['limit' => (int)($a['limit'] ?? 100), 'page' => (int)($a['page'] ?? 1)];
                foreach (['dateFrom', 'dateTo'] as $k) {
                    if (!empty($a[$k])) {
                        $q[$k] = (string)$a[$k];
                    }
                }
                return $c->get('/api/reports/' . (int)$a['reportId'], $q);
            },
        ],

        /* ---------- Segmente & Kampagnen ---------- */
        'mautic_create_segment' => [
            'title' => 'Segment anlegen',
            'description' => 'Legt ein Segment an. Ohne filters entsteht ein statisches Segment, in das man Kontakte einzeln aufnimmt. Dynamisch z. B. filters=[{"glue":"and","field":"city","object":"lead","type":"text","operator":"=","properties":{"filter":"Koserow"}}].',
            'schema' => obj([
                'name' => p_str('Name'),
                'alias' => p_str('Kurzname (optional)'),
                'description' => p_str('Beschreibung'),
                'isPublished' => p_bool('Aktiv (Standard: true)'),
                'isGlobal' => p_bool('Für alle Benutzer sichtbar (Standard: true)'),
                'filters' => p_arr('Filterregeln', ['type' => 'object', 'additionalProperties' => true]),
            ], ['name']),
            'annotations' => WR,
            'handler' => function (MauticClient $c, array $a) {
                $body = ['name' => (string)$a['name'], 'isPublished' => $a['isPublished'] ?? true, 'isGlobal' => $a['isGlobal'] ?? true];
                foreach (['alias', 'description', 'filters'] as $k) {
                    if (isset($a[$k])) {
                        $body[$k] = $a[$k];
                    }
                }
                $r = $c->request('POST', '/api/segments/new', [], $body);
                return ['ok' => true, 'segment' => $r['list'] ?? $r];
            },
        ],

        'mautic_segment_membership' => [
            'title' => 'Kontakt in Segment aufnehmen oder entfernen',
            'description' => 'Fügt einen Kontakt einem Segment hinzu oder entfernt ihn. Achtung: Aufnahme kann Kampagnen und Segment-E-Mails auslösen.',
            'schema' => obj([
                'segmentId' => p_int('Segment-ID'),
                'contactIds' => p_arr('Kontakt-IDs', ['type' => 'integer']),
                'action' => p_str('add oder remove', ['add', 'remove']),
            ], ['segmentId', 'contactIds', 'action']),
            'annotations' => SEND,
            'handler' => function (MauticClient $c, array $a) {
                $sid = (int)$a['segmentId'];
                $ids = array_map('intval', (array)$a['contactIds']);
                if ($a['action'] === 'add' && count($ids) > 1) {
                    return $c->request('POST', "/api/segments/$sid/contacts/add", [], ['ids' => $ids]);
                }
                $out = [];
                foreach ($ids as $cid) {
                    $out[$cid] = $c->request('POST', "/api/segments/$sid/contact/$cid/" . ($a['action'] === 'add' ? 'add' : 'remove'));
                }
                return $out;
            },
        ],

        'mautic_campaign_membership' => [
            'title' => 'Kontakt in Kampagne aufnehmen oder entfernen',
            'description' => 'Fügt Kontakte einer Kampagne hinzu oder entfernt sie. Achtung: Bei aktiven Kampagnen laufen die Schritte (auch E-Mails) sofort an.',
            'schema' => obj([
                'campaignId' => p_int('Kampagnen-ID'),
                'contactIds' => p_arr('Kontakt-IDs', ['type' => 'integer']),
                'action' => p_str('add oder remove', ['add', 'remove']),
            ], ['campaignId', 'contactIds', 'action']),
            'annotations' => SEND,
            'handler' => function (MauticClient $c, array $a) {
                $cmp = (int)$a['campaignId'];
                $out = [];
                foreach (array_map('intval', (array)$a['contactIds']) as $cid) {
                    $out[$cid] = $c->request('POST', "/api/campaigns/$cmp/contact/$cid/" . ($a['action'] === 'add' ? 'add' : 'remove'));
                }
                return $out;
            },
        ],

        'mautic_clone_campaign' => [
            'title' => 'Kampagne duplizieren',
            'description' => 'Erstellt eine Kopie einer Kampagne (unveröffentlicht), z. B. als Vorlage für eine neue Aktion.',
            'schema' => obj(['campaignId' => p_int('Kampagnen-ID')], ['campaignId']),
            'annotations' => WR,
            'handler' => function (MauticClient $c, array $a) {
                $r = $c->request('POST', '/api/campaigns/clone/' . (int)$a['campaignId']);
                return ['ok' => true, 'campaign' => pick($r['campaign'] ?? [], ['id', 'name', 'isPublished'])];
            },
        ],

        /* ---------- E-Mails ---------- */
        'mautic_create_email' => [
            'title' => 'E-Mail-Entwurf anlegen',
            'description' => 'Legt eine E-Mail an, standardmäßig unveröffentlicht. emailType "template" = für Kampagnen/Einzelversand, "list" = Segment-E-Mail (dann segmentIds angeben). HTML vollständig in customHtml.',
            'schema' => obj([
                'name' => p_str('Interner Name'),
                'subject' => p_str('Betreff'),
                'customHtml' => p_str('HTML-Inhalt'),
                'plainText' => p_str('Textversion (optional)'),
                'emailType' => p_str('template oder list', ['template', 'list']),
                'segmentIds' => p_arr('Segmente für emailType=list', ['type' => 'integer']),
                'fromName' => p_str('Absendername (leer = Standard)'),
                'fromAddress' => p_str('Absenderadresse (leer = Standard)'),
                'replyToAddress' => p_str('Antwortadresse'),
                'preheader' => p_str('Vorschautext'),
                'language' => p_str('Sprache, z. B. de'),
                'categoryId' => p_int('Kategorie-ID'),
                'isPublished' => p_bool('Sofort veröffentlichen (Standard: false)'),
            ], ['name', 'subject', 'customHtml']),
            'annotations' => WR,
            'handler' => function (MauticClient $c, array $a) {
                $body = [
                    'name' => (string)$a['name'],
                    'subject' => (string)$a['subject'],
                    'customHtml' => (string)$a['customHtml'],
                    'emailType' => (string)($a['emailType'] ?? 'template'),
                    'isPublished' => (bool)($a['isPublished'] ?? false),
                    'language' => (string)($a['language'] ?? 'de'),
                ];
                foreach (['plainText', 'fromName', 'fromAddress', 'replyToAddress', 'preheader'] as $k) {
                    if (!empty($a[$k])) {
                        $body[$k] = (string)$a[$k];
                    }
                }
                if (!empty($a['segmentIds'])) {
                    $body['lists'] = array_map('intval', (array)$a['segmentIds']);
                }
                if (!empty($a['categoryId'])) {
                    $body['category'] = (int)$a['categoryId'];
                }
                $r = $c->request('POST', '/api/emails/new', [], $body);
                return ['ok' => true, 'email' => slim_email($r['email'] ?? []), 'previewUrl' => email_preview_url($c, (int)($r['email']['id'] ?? 0))];
            },
        ],

        'mautic_update_email' => [
            'title' => 'E-Mail ändern',
            'description' => 'Ändert Felder einer E-Mail (z. B. subject, customHtml, isPublished, fromName, lists). Achtung: Änderungen an veröffentlichten E-Mails gelten sofort für künftige Empfänger.',
            'schema' => obj(['emailId' => p_int('E-Mail-ID'), 'fields' => p_obj('Zu ändernde Felder')], ['emailId', 'fields']),
            'annotations' => UPD,
            'handler' => function (MauticClient $c, array $a) {
                $r = $c->request('PATCH', '/api/emails/' . (int)$a['emailId'] . '/edit', [], (array)$a['fields']);
                return ['ok' => true, 'email' => slim_email($r['email'] ?? [])];
            },
        ],

        /* ---------- Kampagnen-Baukasten ---------- */
        'mautic_build_campaign' => [
            'title' => 'Kampagne mit Ablauf bauen',
            'description' => "Legt eine Kampagne mit komplettem Ablauf an (immer unveröffentlicht) oder ersetzt den Ablauf einer unveröffentlichten Kampagne.\n"
                . "Einstieg: segmentIds und/oder formIds. Ablauf: steps, jeder Schritt mit eindeutigem key; parent = key des vorherigen Schritts (leer = Startschritt), "
                . "path = yes/no, wenn der parent eine Entscheidung oder Bedingung ist; delay = Wartezeit vor dem Schritt.\n"
                . "Häufige Typen:\n"
                . "Aktionen (eventType action): email.send {email: ID, email_type: marketing|transactional}; lead.changepoints {points: 10}; "
                . "lead.changetags {add_tags: [..], remove_tags: [..]}; lead.changelist {addToLists: [IDs], removeFromLists: [IDs]}; "
                . "lead.updatelead {feldalias: wert}; stage.change {stage: ID}; campaign.addremovelead {addTo: [IDs], removeFrom: [IDs]}; lead.changeowner {owner: ID}.\n"
                . "Entscheidungen (eventType decision, Kontakt tut etwas): email.open und email.click (parent muss email.send sein, properties leer); "
                . "page.pagehit {pages: [IDs], url: ''}; form.submit {forms: [IDs]}; asset.download {assets: [IDs]}.\n"
                . "Bedingungen (eventType condition, wird geprüft): lead.field_value {field: 'city', operator: '=', value: 'Koserow'}; lead.tags {tags: [..]}; lead.segments {segments: [IDs]}.\n"
                . "Bei Unsicherheit über das Format einer Eigenschaft eine bestehende Kampagne mit mautic_get (resource campaigns) ansehen und das Format übernehmen.",
            'schema' => obj([
                'campaignId' => p_int('Vorhandene, unveröffentlichte Kampagne ersetzen (leer = neu anlegen)'),
                'name' => p_str('Name der Kampagne'),
                'description' => p_str('Beschreibung'),
                'segmentIds' => p_arr('Einstieg über Segmente', ['type' => 'integer']),
                'formIds' => p_arr('Einstieg über Formulare', ['type' => 'integer']),
                'allowRestart' => p_bool('Kontakte dürfen die Kampagne mehrfach durchlaufen'),
                'steps' => p_arr('Schritte des Ablaufs', obj([
                    'key' => p_str('Eindeutiger Kurzname, z. B. s1'),
                    'name' => p_str('Anzeigename'),
                    'type' => p_str('Ereignistyp, z. B. email.send'),
                    'eventType' => p_str('action, decision oder condition', ['action', 'decision', 'condition']),
                    'properties' => p_obj('Einstellungen des Schritts'),
                    'parent' => p_str('key des vorherigen Schritts (leer = Startschritt)'),
                    'path' => p_str('yes oder no (nur nach Entscheidung/Bedingung)', ['yes', 'no']),
                    'delay' => obj([
                        'amount' => p_int('Anzahl'),
                        'unit' => p_str('Einheit', ['minutes', 'hours', 'days', 'months', 'years']),
                    ]),
                    'date' => p_str('Statt delay: fester Zeitpunkt YYYY-MM-DD HH:MM'),
                ], ['key', 'name', 'type', 'eventType'])),
            ], ['name', 'steps']),
            'annotations' => WR,
            'handler' => function (MauticClient $c, array $a) {
                $body = build_campaign_body($a);
                if (!empty($a['campaignId'])) {
                    $id = (int)$a['campaignId'];
                    $cur = $c->get("/api/campaigns/$id")['campaign'] ?? [];
                    if (!empty($cur['isPublished'])) {
                        throw new RuntimeException('Die Kampagne ist veröffentlicht. Laufende Kampagnen werden nicht überschrieben; bitte erst in Mautic deaktivieren oder mit mautic_clone_campaign eine Kopie bearbeiten.');
                    }
                    $r = $c->request('PUT', "/api/campaigns/$id/edit", [], $body);
                } else {
                    $r = $c->request('POST', '/api/campaigns/new', [], $body);
                }
                $camp = $r['campaign'] ?? [];
                return [
                    'ok' => true,
                    'campaignId' => $camp['id'] ?? null,
                    'name' => $camp['name'] ?? null,
                    'isPublished' => $camp['isPublished'] ?? false,
                    'events' => array_map(fn($e) => pick((array)$e, ['id', 'name', 'type', 'eventType', 'decisionPath', 'triggerMode', 'triggerInterval', 'triggerIntervalUnit']), as_list($camp['events'] ?? [])),
                    'hinweis' => 'Unveröffentlicht angelegt. Bitte im Mautic-Kampagnen-Builder prüfen und dort veröffentlichen: ' . rtrim((string)$c->cfg('mautic_url'), '/') . '/s/campaigns/edit/' . ($camp['id'] ?? ''),
                ];
            },
        ],

        /* ---------- E-Mail auf Basis einer vorhandenen ---------- */
        'mautic_duplicate_email' => [
            'title' => 'E-Mail als Vorlage duplizieren',
            'description' => 'Kopiert eine vorhandene E-Mail mit Design (Theme, HTML, Absender, Kategorie) als unveröffentlichten Entwurf. So entstehen neue E-Mails im eigenen Markendesign: duplizieren, dann mit mautic_update_email Betreff und Inhalte im HTML ersetzen.',
            'schema' => obj([
                'sourceEmailId' => p_int('ID der Vorlage'),
                'name' => p_str('Interner Name der neuen E-Mail'),
                'subject' => p_str('Betreff (leer = wie Vorlage)'),
                'emailType' => p_str('template oder list (leer = wie Vorlage)', ['template', 'list']),
                'segmentIds' => p_arr('Segmente bei emailType=list', ['type' => 'integer']),
            ], ['sourceEmailId', 'name']),
            'annotations' => WR,
            'handler' => function (MauticClient $c, array $a) {
                $src = $c->get('/api/emails/' . (int)$a['sourceEmailId'])['email'] ?? null;
                if (!$src) {
                    throw new RuntimeException('Vorlage nicht gefunden');
                }
                $body = [];
                foreach (['subject', 'customHtml', 'plainText', 'template', 'fromName', 'fromAddress', 'replyToAddress', 'bccAddress',
                    'preheader', 'language', 'utmTags', 'headers', 'useOwnerAsMailer', 'emailType'] as $k) {
                    if (isset($src[$k]) && $src[$k] !== '' && $src[$k] !== null) {
                        $body[$k] = $src[$k];
                    }
                }
                if (isset($src['category']['id'])) {
                    $body['category'] = (int)$src['category']['id'];
                }
                $body['name'] = (string)$a['name'];
                $body['isPublished'] = false;
                if (!empty($a['subject'])) {
                    $body['subject'] = (string)$a['subject'];
                }
                if (!empty($a['emailType'])) {
                    $body['emailType'] = (string)$a['emailType'];
                }
                if (!empty($a['segmentIds'])) {
                    $body['lists'] = array_map('intval', (array)$a['segmentIds']);
                } elseif (($body['emailType'] ?? '') === 'list' && !empty($src['lists'])) {
                    $body['lists'] = array_map(fn($l) => (int)$l['id'], as_list($src['lists']));
                }
                $r = $c->request('POST', '/api/emails/new', [], $body);
                $new = $r['email'] ?? [];
                return [
                    'ok' => true,
                    'email' => slim_email($new),
                    'previewUrl' => email_preview_url($c, (int)($new['id'] ?? 0)),
                    'customHtml' => $new['customHtml'] ?? null,
                ];
            },
        ],

        'mautic_send_test_email' => [
            'title' => 'Testmail an mich senden',
            'description' => 'Sendet eine E-Mail an die in config.php hinterlegte Testadresse (test_recipient), nie an andere Empfänger. Ist der Testkontakt noch nicht vorhanden, wird er angelegt. Liefert zusätzlich den Vorschau-Link.',
            'schema' => obj(['emailId' => p_int('E-Mail-ID')], ['emailId']),
            'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => true],
            'handler' => function (MauticClient $c, array $a) {
                $to = trim((string)$c->cfg('test_recipient', ''));
                if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
                    throw new RuntimeException('Bitte in config.php bei test_recipient deine eigene E-Mail-Adresse eintragen.');
                }
                $eid = (int)$a['emailId'];
                $found = $c->get('/api/contacts', ['search' => 'email:' . $to, 'limit' => 1, 'minimal' => 1]);
                $list = as_list($found['contacts'] ?? []);
                if ($list) {
                    $cid = (int)$list[0]['id'];
                } else {
                    $new = $c->request('POST', '/api/contacts/new', [], ['email' => $to, 'firstname' => 'Test', 'lastname' => 'Empfänger', 'tags' => ['mcp-test']]);
                    $cid = (int)($new['contact']['id'] ?? 0);
                }
                try {
                    $r = $c->request('POST', "/api/emails/$eid/contact/$cid/send");
                } catch (MauticError $e) {
                    if (strpos($e->getMessage(), '404') !== false) {
                        throw new RuntimeException('Mautic versendet über die API nur veröffentlichte E-Mails. Für Entwürfe bitte den Vorschau-Link nutzen: ' . email_preview_url($c, $eid));
                    }
                    throw $e;
                }
                return ['ok' => true, 'sentTo' => $to, 'contactId' => $cid, 'result' => $r, 'previewUrl' => email_preview_url($c, $eid)];
            },
        ],

        /* ---------- Kontakte in Mengen ---------- */
        'mautic_upsert_contacts' => [
            'title' => 'Viele Kontakte anlegen oder aktualisieren',
            'description' => 'Legt bis zu 100 Kontakte auf einmal an. Kontakte, die über ein eindeutiges Feld (normalerweise E-Mail) schon existieren, werden aktualisiert. Jeder Eintrag: Feldwerte nach Alias, z. B. {"email":"…","firstname":"…","tags":["messe-2026"]}.',
            'schema' => obj(['contacts' => p_arr('Liste der Kontakte (max. 100)', ['type' => 'object', 'additionalProperties' => true])], ['contacts']),
            'annotations' => WR,
            'handler' => function (MauticClient $c, array $a) {
                $list = array_values((array)$a['contacts']);
                if (count($list) > 100) {
                    throw new InvalidArgumentException('Maximal 100 Kontakte pro Aufruf.');
                }
                $r = $c->request('POST', '/api/contacts/batch/new', [], $list);
                $out = [];
                foreach (as_list($r['contacts'] ?? []) as $i => $ct) {
                    $s = slim_contact((array)$ct);
                    $out[] = ['id' => $s['id'], 'email' => $s['fields']['email'] ?? null, 'status' => $r['statusCodes'][$i] ?? null];
                }
                return ['ok' => true, 'count' => count($out), 'contacts' => $out, 'errors' => $r['errors'] ?? null];
            },
        ],

        /* ---------- Weitere Objekte anlegen/ändern ---------- */
        'mautic_create' => [
            'title' => 'Objekt anlegen (Felder, Scoring, Stages, Firmen …)',
            'description' => "Legt ein Objekt in einem dieser Bereiche an. Punkte-Aktionen, Trigger und Stages werden unveröffentlicht angelegt, außer isPublished ist ausdrücklich true.\n"
                . "fields/contact, fields/company: {label, alias, type (text, textarea, email, number, tel, url, date, datetime, boolean, select, multiselect, country, region, timezone, locale, lookup), group (core, social, personal, professional), properties: {list: [{label, value}]} für select}.\n"
                . "points (Punkte-Aktion): {name, delta, type (email.open, email.send, form.submit, url.hit, asset.download, page.hit), properties: z. B. {emails: [IDs]} oder {forms: [IDs]}}.\n"
                . "points/triggers: {name, points (Schwellenwert), triggerExistingLeads, events: [{name, type (email.send, lead.changetags, campaign.changecampaign, plugin.leadpush), properties, order}]}.\n"
                . "points/groups (Punktegruppen): {name, description}.\n"
                . "stages: {name, weight, description}. companies: {companyname, companyemail, companycity, companywebsite, …}. tags: {tag}. categories: {title, bundle (email, page, asset, form, campaign, global)} – Kategorien sind auch die E-Mail-Themen.",
            'schema' => obj([
                'resource' => p_str('Bereich', CREATE_RESOURCES),
                'data' => p_obj('Felder des neuen Objekts'),
            ], ['resource', 'data']),
            'annotations' => WR,
            'handler' => function (MauticClient $c, array $a) {
                $res = (string)$a['resource'];
                if (!in_array($res, CREATE_RESOURCES, true)) {
                    throw new InvalidArgumentException("Unbekannter Bereich $res");
                }
                $data = (array)$a['data'];
                if (in_array($res, ['points', 'points/triggers', 'stages'], true) && !array_key_exists('isPublished', $data)) {
                    $data['isPublished'] = false;
                }
                return ['ok' => true, 'result' => $c->request('POST', "/api/$res/new", [], $data)];
            },
        ],

        'mautic_update' => [
            'title' => 'Objekt ändern',
            'description' => 'Ändert einzelne Felder eines Objekts in einem der Bereiche von mautic_create sowie bei Segmenten (segments), Formularen (forms), Seiten (pages) und Kampagnen-Stammdaten (campaigns: name, description, isPublished). Nicht angegebene Felder bleiben unverändert.',
            'schema' => obj([
                'resource' => p_str('Bereich', array_merge(CREATE_RESOURCES, ['segments', 'forms', 'pages', 'campaigns'])),
                'id' => p_int('ID'),
                'fields' => p_obj('Zu ändernde Felder'),
            ], ['resource', 'id', 'fields']),
            'annotations' => UPD,
            'handler' => function (MauticClient $c, array $a) {
                $res = (string)$a['resource'];
                if (!in_array($res, array_merge(CREATE_RESOURCES, ['segments', 'forms', 'pages', 'campaigns']), true)) {
                    throw new InvalidArgumentException("Unbekannter Bereich $res");
                }
                $fields = (array)$a['fields'];
                if ($res === 'campaigns') {
                    $fields = array_intersect_key($fields, array_flip(['name', 'description', 'isPublished', 'publishUp', 'publishDown', 'allowRestart']));
                }
                return ['ok' => true, 'result' => $c->request('PATCH', "/api/$res/" . (int)$a['id'] . '/edit', [], $fields)];
            },
        ],

        'mautic_assign_contact' => [
            'title' => 'Kontakt einer Stage oder Firma zuordnen',
            'description' => 'Setzt die Stage eines Kontakts oder ordnet ihn einer Firma zu (bzw. entfernt die Zuordnung).',
            'schema' => obj([
                'target' => p_str('stage oder company', ['stage', 'company']),
                'targetId' => p_int('ID der Stage bzw. Firma'),
                'contactIds' => p_arr('Kontakt-IDs', ['type' => 'integer']),
                'action' => p_str('add oder remove', ['add', 'remove']),
            ], ['target', 'targetId', 'contactIds', 'action']),
            'annotations' => UPD,
            'handler' => function (MauticClient $c, array $a) {
                $base = $a['target'] === 'stage' ? 'stages' : 'companies';
                $tid = (int)$a['targetId'];
                $op = $a['action'] === 'remove' ? 'remove' : 'add';
                $out = [];
                foreach (array_map('intval', (array)$a['contactIds']) as $cid) {
                    $out[$cid] = $c->request('POST', "/api/$base/$tid/contact/$cid/$op");
                }
                return $out;
            },
        ],

        'mautic_group_points' => [
            'title' => 'Punkte in einer Punktegruppe ändern',
            'description' => 'Ändert die Punkte eines Kontakts in einer Punktegruppe (Mautic 5.1+), z. B. getrennte Scores für "Interesse Vermietung" und "Interesse Werbung".',
            'schema' => obj([
                'contactId' => p_int('Kontakt-ID'),
                'groupId' => p_int('Punktegruppen-ID'),
                'delta' => p_int('Änderung, z. B. 10 oder -5'),
            ], ['contactId', 'groupId', 'delta']),
            'annotations' => WR,
            'handler' => function (MauticClient $c, array $a) {
                $d = (int)$a['delta'];
                $op = $d >= 0 ? 'plus' : 'minus';
                return $c->request('POST', '/api/contacts/' . (int)$a['contactId'] . '/points/groups/' . (int)$a['groupId'] . "/$op/" . abs($d));
            },
        ],

        'mautic_projects' => [
            'title' => 'Projekte (Mautic 7)',
            'description' => 'Listet Projekte oder legt ein neues an. Projekte bündeln Kampagnen, E-Mails, Segmente usw. Die Zuordnung eines Objekts zu einem Projekt erfolgt mit mautic_api über die API v2 (Pfad /api/v2/…).',
            'schema' => obj([
                'action' => p_str('list oder create', ['list', 'create']),
                'name' => p_str('Name (bei create)'),
                'description' => p_str('Beschreibung (bei create)'),
            ], ['action']),
            'annotations' => WR,
            'handler' => function (MauticClient $c, array $a) {
                if ($a['action'] === 'create') {
                    if (empty($a['name'])) {
                        throw new InvalidArgumentException('name fehlt');
                    }
                    return $c->request('POST', '/api/v2/projects', [], array_filter(['name' => (string)$a['name'], 'description' => $a['description'] ?? null]));
                }
                return $c->get('/api/v2/projects', ['itemsPerPage' => 100]);
            },
        ],

        /* ---------- Generischer Zugriff ---------- */
        'mautic_api' => [
            'title' => 'Beliebiger Mautic-API-Aufruf',
            'description' => 'Direkter Zugriff auf die Mautic-REST-API für alles ohne eigenes Tool, z. B. GET /api/companies, POST /api/companies/new, POST /api/companies/{id}/contact/{contactId}/add, GET /api/stages, POST /api/stages/{id}/contact/{contactId}/add, POST /api/tags/new, GET /api/assets, POST /api/campaigns/new. Pfad beginnt mit /api/. DELETE nur, wenn in der Konfiguration erlaubt; E-Mail-Versand nur über die Versand-Tools.',
            'schema' => obj([
                'method' => p_str('HTTP-Methode', ['GET', 'POST', 'PATCH', 'PUT', 'DELETE']),
                'path' => p_str('Pfad, z. B. /api/companies'),
                'query' => p_obj('Query-Parameter'),
                'body' => p_obj('JSON-Body'),
            ], ['method', 'path']),
            'annotations' => SEND,
            'handler' => function (MauticClient $c, array $a) {
                $m = strtoupper((string)$a['method']);
                $path = (string)$a['path'];
                if ($m === 'DELETE' || preg_match('#/delete$#', $path)) {
                    if (empty($c->cfg('allow_delete'))) {
                        throw new RuntimeException('Löschen ist in config.php nicht erlaubt (allow_delete).');
                    }
                }
                if (preg_match('#^/api/(emails|smses)/.*send#', $path) && empty($c->cfg('allow_send'))) {
                    throw new RuntimeException('Versenden ist in config.php nicht erlaubt (allow_send).');
                }
                return $c->request($m, $path, (array)($a['query'] ?? []), isset($a['body']) ? (array)$a['body'] : null);
            },
        ],
    ];

    /* ---------- Versand (nur wenn erlaubt) ---------- */
    if (!empty($cfg['allow_send'])) {
        $reg['mautic_send_email_to_contact'] = [
            'title' => 'E-Mail an einen Kontakt senden',
            'description' => 'Sendet eine veröffentlichte Vorlagen-E-Mail (emailType template) sofort an einen Kontakt. Nur nach ausdrücklicher Bestätigung.',
            'schema' => obj(['emailId' => p_int('E-Mail-ID'), 'contactId' => p_int('Kontakt-ID')], ['emailId', 'contactId']),
            'annotations' => SEND,
            'handler' => fn(MauticClient $c, array $a) => $c->request('POST', '/api/emails/' . (int)$a['emailId'] . '/contact/' . (int)$a['contactId'] . '/send'),
        ];
        $reg['mautic_send_segment_email'] = [
            'title' => 'Segment-E-Mail versenden',
            'description' => 'Versendet eine veröffentlichte Segment-E-Mail (emailType list) an alle noch nicht erreichten Kontakte ihrer Segmente. Nicht rückgängig zu machen, nur nach ausdrücklicher Bestätigung mit Empfängerzahl.',
            'schema' => obj(['emailId' => p_int('E-Mail-ID')], ['emailId']),
            'annotations' => SEND,
            'handler' => fn(MauticClient $c, array $a) => $c->request('POST', '/api/emails/' . (int)$a['emailId'] . '/send'),
        ];
    }

    return $reg;
}

/* ------------------------------------------------------------------------- */

if (PHP_SAPI !== 'cli') {
    main($CFG);
}
