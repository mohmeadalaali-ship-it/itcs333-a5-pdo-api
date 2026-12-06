<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../../src/db.php';

function respond(int $status, $payload): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function format_product(array $row): array
{
    return [
        'id'    => (int) $row['id'],
        'name'  => (string) $row['name'],
        'price' => (float) $row['price'],
        'stock' => (int) $row['stock'],
    ];
}

function read_id(): ?int
{
    if (!isset($_GET['id'])) {
        return null;
    }

    $raw = $_GET['id'];
    if (!is_string($raw) || !preg_match('/^[0-9]{1,18}$/', $raw)) {
        return 0;
    }

    return max(0, (int) $raw);
}

function read_json_body(): ?array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return null;
    }

    $data = json_decode($raw, true);
    if (json_last_error() !== JSON_ERROR_NONE || !is_array($data)) {
        return null;
    }

    return $data;
}

function str_len(string $value): int
{
    return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
}

function validate_product(?array $body): array
{
    if ($body === null) {
        return [[], ['body' => 'a valid JSON object body is required']];
    }

    $clean  = [];
    $errors = [];

    if (!isset($body['name']) || !is_string($body['name'])) {
        $errors['name'] = 'name is required and must be a string';
    } else {
        $name = trim($body['name']);
        $length = str_len($name);
        if ($length < 1 || $length > 100) {
            $errors['name'] = 'name must be between 1 and 100 characters';
        } else {
            $clean['name'] = $name;
        }
    }

    if (!array_key_exists('price', $body)) {
        $errors['price'] = 'price is required';
    } else {
        $price = $body['price'];
        $valid = is_int($price) || is_float($price) || (is_string($price) && is_numeric($price));
        if ($valid) {
            $price = (float) $price;
            $valid = is_finite($price) && $price >= 0;
        }
        if (!$valid) {
            $errors['price'] = 'price must be a number greater than or equal to 0';
        } else {
            $clean['price'] = $price;
        }
    }

    if (!isset($body['stock'])) {
        $clean['stock'] = 0;
    } else {
        $stock = $body['stock'];
        $valid = false;

        if (is_int($stock)) {
            $valid = true;
        } elseif (is_string($stock) && preg_match('/^[0-9]{1,18}$/', $stock)) {
            $stock = (int) $stock;
            $valid = true;
        } elseif (is_float($stock) && is_finite($stock) && floor($stock) === $stock && abs($stock) < 1e15) {
            $stock = (int) $stock;
            $valid = true;
        }

        if (!$valid || $stock < 0) {
            $errors['stock'] = 'stock must be an integer greater than or equal to 0';
        } else {
            $clean['stock'] = $stock;
        }
    }

    return [$clean, $errors];
}

function find_product(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare('SELECT id, name, price, stock FROM products WHERE id = :id');
    $stmt->bindValue(':id', $id, PDO::PARAM_INT);
    $stmt->execute();

    $row = $stmt->fetch();
    return $row === false ? null : format_product($row);
}

function require_existing_id(PDO $pdo): int
{
    $id = read_id();

    if ($id === null) {
        respond(400, ['error' => 'id is required']);
    }
    if ($id === 0 || find_product($pdo, $id) === null) {
        respond(404, ['error' => 'not found']);
    }

    return $id;
}

function validated_input(): array
{
    [$clean, $errors] = validate_product(read_json_body());

    if ($errors) {
        respond(422, ['error' => 'validation', 'fields' => $errors]);
    }

    return $clean;
}

try {
    $pdo    = db();
    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

    switch ($method) {
        case 'GET':
            $id = read_id();

            if ($id === null) {
                $stmt = $pdo->prepare('SELECT id, name, price, stock FROM products ORDER BY id ASC');
                $stmt->execute();
                respond(200, array_map('format_product', $stmt->fetchAll()));
            }

            $product = $id > 0 ? find_product($pdo, $id) : null;
            if ($product === null) {
                respond(404, ['error' => 'not found']);
            }

            respond(200, $product);
            break;

        case 'POST':
            $data = validated_input();

            $stmt = $pdo->prepare(
                'INSERT INTO products (name, price, stock) VALUES (:name, :price, :stock)'
            );
            $stmt->bindValue(':name', $data['name'], PDO::PARAM_STR);
            $stmt->bindValue(':price', (string) $data['price'], PDO::PARAM_STR);
            $stmt->bindValue(':stock', $data['stock'], PDO::PARAM_INT);
            $stmt->execute();

            $newId = (int) $pdo->lastInsertId();
            respond(201, find_product($pdo, $newId) ?? (['id' => $newId] + $data));
            break;

        case 'PUT':
            $id   = require_existing_id($pdo);
            $data = validated_input();

            $stmt = $pdo->prepare(
                'UPDATE products SET name = :name, price = :price, stock = :stock WHERE id = :id'
            );
            $stmt->bindValue(':name', $data['name'], PDO::PARAM_STR);
            $stmt->bindValue(':price', (string) $data['price'], PDO::PARAM_STR);
            $stmt->bindValue(':stock', $data['stock'], PDO::PARAM_INT);
            $stmt->bindValue(':id', $id, PDO::PARAM_INT);
            $stmt->execute();

            respond(200, find_product($pdo, $id));
            break;

        case 'DELETE':
            $id = require_existing_id($pdo);

            $stmt = $pdo->prepare('DELETE FROM products WHERE id = :id');
            $stmt->bindValue(':id', $id, PDO::PARAM_INT);
            $stmt->execute();

            respond(200, ['deleted' => true]);
            break;

        default:
            header('Allow: GET, POST, PUT, DELETE');
            respond(405, ['error' => 'method not allowed']);
    }
} catch (PDOException $e) {
    respond(500, ['error' => 'database error']);
} catch (Throwable $e) {
    respond(500, ['error' => 'server error']);
}