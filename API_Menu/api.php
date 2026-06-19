<?php
declare(strict_types=1);

require __DIR__ . '/db.php';

header('Content-Type: application/json; charset=utf-8');

$entities = [
    'reservations' => [
        'table' => 'reservations',
        'fields' => ['customer_name', 'phone', 'reservation_date', 'reservation_time', 'guests', 'table_number', 'notes'],
        'required' => ['customer_name', 'reservation_date', 'reservation_time', 'guests', 'table_number'],
    ],
    'menu-items' => [
        'table' => 'menu_items',
        'fields' => ['name', 'category', 'price', 'available', 'description'],
        'required' => ['name', 'category', 'price'],
    ],
    'orders' => [
        'table' => 'orders',
        'fields' => ['table_number', 'customer_name', 'items', 'status', 'total', 'notes'],
        'required' => ['table_number', 'items', 'status', 'total'],
    ],
    'feedback' => [
        'table' => 'feedback',
        'fields' => ['customer_name', 'rating', 'comment', 'visit_date'],
        'required' => ['customer_name', 'rating', 'comment'],
    ],
];

function respond(mixed $data, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function readPayload(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return [];
    }

    $data = json_decode($raw, true);
    if (!is_array($data)) {
        respond(['error' => 'JSON non valido'], 400);
    }

    return $data;
}

function normalizeValue(string $field, mixed $value): mixed
{
    if (in_array($field, ['guests', 'table_number', 'rating', 'available'], true)) {
        return (int) $value;
    }

    if (in_array($field, ['price', 'total'], true)) {
        return (float) $value;
    }

    return $value ?? '';
}

function cleanPayload(array $config, array $payload, bool $partial = false): array
{
    if (!$partial) {
        foreach ($config['required'] as $field) {
            if (!array_key_exists($field, $payload) || $payload[$field] === '' || $payload[$field] === null) {
                respond(['error' => "Campo obbligatorio mancante: $field"], 400);
            }
        }
    }

    $clean = [];
    foreach ($config['fields'] as $field) {
        if (array_key_exists($field, $payload)) {
            $clean[$field] = normalizeValue($field, $payload[$field]);
        }
    }

    if ($clean === []) {
        respond(['error' => 'Nessun campo valido inviato'], 400);
    }

    return $clean;
}

function fetchRecord(PDO $pdo, string $table, int $id): ?array
{
    $stmt = $pdo->prepare("SELECT * FROM `$table` WHERE id = ?");
    $stmt->execute([$id]);
    $record = $stmt->fetch();
    return $record ?: null;
}

$entity = $_GET['entity'] ?? '';
$id = isset($_GET['id']) ? (int) $_GET['id'] : null;

if (!isset($entities[$entity])) {
    respond(['error' => 'Entita non valida'], 404);
}

$config = $entities[$entity];
$table = $config['table'];
$method = $_SERVER['REQUEST_METHOD'];

try {
    $pdo = db();

    if ($method === 'GET') {
        if ($id !== null) {
            $record = fetchRecord($pdo, $table, $id);
            if (!$record) {
                respond(['error' => 'Record non trovato'], 404);
            }
            respond($record);
        }

        $stmt = $pdo->query("SELECT * FROM `$table` ORDER BY id DESC");
        respond($stmt->fetchAll());
    }

    if ($method === 'POST') {
        $data = cleanPayload($config, readPayload());
        $fields = array_keys($data);
        $columns = implode(', ', array_map(fn($field) => "`$field`", $fields));
        $placeholders = implode(', ', array_fill(0, count($fields), '?'));

        $stmt = $pdo->prepare("INSERT INTO `$table` ($columns) VALUES ($placeholders)");
        $stmt->execute(array_values($data));

        respond(fetchRecord($pdo, $table, (int) $pdo->lastInsertId()), 201);
    }

    if ($method === 'PUT') {
        if ($id === null) {
            respond(['error' => 'ID mancante'], 400);
        }

        $data = cleanPayload($config, readPayload(), true);
        $assignments = implode(', ', array_map(fn($field) => "`$field` = ?", array_keys($data)));
        $stmt = $pdo->prepare("UPDATE `$table` SET $assignments WHERE id = ?");
        $stmt->execute([...array_values($data), $id]);

        if ($stmt->rowCount() === 0 && fetchRecord($pdo, $table, $id) === null) {
            respond(['error' => 'Record non trovato'], 404);
        }

        respond(fetchRecord($pdo, $table, $id));
    }

    if ($method === 'DELETE') {
        if ($id === null) {
            respond(['error' => 'ID mancante'], 400);
        }

        $stmt = $pdo->prepare("DELETE FROM `$table` WHERE id = ?");
        $stmt->execute([$id]);

        if ($stmt->rowCount() === 0) {
            respond(['error' => 'Record non trovato'], 404);
        }

        respond(['deleted' => true]);
    }

    respond(['error' => 'Metodo non supportato'], 405);
} catch (PDOException $exception) {
    respond(['error' => 'Errore database: ' . $exception->getMessage()], 500);
}
