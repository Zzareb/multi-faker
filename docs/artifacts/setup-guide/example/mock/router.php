<?php

declare(strict_types=1);
// Practice targets for the multi-faker guide: a catalog API (API key) and an orders API (OAuth2
// client credentials), one PHP built-in server. Run: php -S 127.0.0.1:8099 router.php
// State is kept in state.json next to this file; delete it to start over.

const API_KEY = 'cat_test_123';
const CLIENT_ID = 'multi-faker';
const CLIENT_SECRET = 'orders-secret';

$file = __DIR__.'/state.json';
$state = is_file($file) ? json_decode(file_get_contents($file), true) : ['products' => [], 'orders' => [], 'tokens' => [], 'seq' => 0];
$save = static function () use (&$state, $file): void { file_put_contents($file, json_encode($state, \JSON_PRETTY_PRINT)); };
$json = static function (int $status, mixed $body, array $headers = []): bool {
    http_response_code($status);
    header('Content-Type: application/json');
    foreach ($headers as $name => $value) {
        header("$name: $value");
    }
    echo null === $body ? '' : json_encode($body);

    return true;
};

$method = $_SERVER['REQUEST_METHOD'];
$path = parse_url($_SERVER['REQUEST_URI'], \PHP_URL_PATH);
parse_str((string) parse_url($_SERVER['REQUEST_URI'], \PHP_URL_QUERY), $query);
$input = json_decode(file_get_contents('php://input') ?: '[]', true) ?: [];
$headers = array_change_key_case(getallheaders());

// ---- OAuth2 token endpoint (client credentials) ----
if ('POST' === $method && '/oauth/token' === $path) {
    $ok = 'client_credentials' === ($_POST['grant_type'] ?? '') && CLIENT_ID === ($_POST['client_id'] ?? '') && CLIENT_SECRET === ($_POST['client_secret'] ?? '');
    if (!$ok) {
        return $json(401, ['error' => 'invalid_client']);
    }
    $token = 'tok_'.bin2hex(random_bytes(8));
    $state['tokens'][] = $token;
    $save();

    return $json(200, ['access_token' => $token, 'token_type' => 'Bearer', 'expires_in' => 300]);
}

// ---- Catalog API: X-Api-Key ----
if (str_starts_with($path, '/catalog/')) {
    if (API_KEY !== ($headers['x-api-key'] ?? null)) {
        return $json(401, ['error' => 'invalid or missing X-Api-Key']);
    }
    if ('POST' === $method && '/catalog/products' === $path) {
        foreach (['sku', 'name', 'price'] as $field) {
            if (!isset($input[$field])) {
                return $json(422, ['error' => "$field is required"]);
            }
        }
        foreach ($state['products'] as $p) {
            if ($p['sku'] === $input['sku']) {
                return $json(409, ['error' => 'sku already exists']);
            }
        }
        $product = ['id' => sprintf('prd_%04d', ++$state['seq']), 'sku' => $input['sku'], 'name' => $input['name'], 'price' => $input['price'], 'currency' => $input['currency'] ?? 'EUR'];
        $state['products'][$product['id']] = $product;
        $save();

        return $json(201, $product);
    }
    if ('GET' === $method && '/catalog/products' === $path) {
        $items = array_values(array_filter($state['products'], static fn (array $p): bool => !isset($query['sku']) || $p['sku'] === $query['sku']));

        return $json(200, ['items' => $items, 'count' => count($items)]);
    }
    if ('DELETE' === $method && preg_match('#^/catalog/products/([\w-]+)$#', $path, $m)) {
        $found = isset($state['products'][$m[1]]);
        unset($state['products'][$m[1]]);
        $save();

        return $json($found ? 204 : 404, null);
    }

    return $json(404, ['error' => 'not found']);
}

// ---- Orders API: Bearer token from /oauth/token ----
if (str_starts_with($path, '/orders/')) {
    $token = preg_replace('/^Bearer\s+/i', '', $headers['authorization'] ?? '');
    if (!in_array($token, $state['tokens'], true)) {
        return $json(401, ['error' => 'invalid token']);
    }
    if ('POST' === $method && '/orders/api/orders' === $path) {
        foreach (['reference', 'customer_id', 'product_id', 'quantity', 'unit_price'] as $field) {
            if (!isset($input[$field])) {
                return $json(422, ['error' => "$field is required"]);
            }
        }
        $id = sprintf('ord_%04d', ++$state['seq']);
        $state['orders'][$id] = ['id' => $id] + $input;
        $save();

        return $json(201, ['status' => 'created'], ['Location' => "/orders/api/orders/$id"]);
    }
    if ('GET' === $method && '/orders/api/orders' === $path) {
        $items = array_values(array_filter($state['orders'], static fn (array $o): bool => !isset($query['reference']) || $o['reference'] === $query['reference']));

        return $json(200, $items);
    }
    if ('DELETE' === $method && preg_match('#^/orders/api/orders/([\w-]+)$#', $path, $m)) {
        $found = isset($state['orders'][$m[1]]);
        unset($state['orders'][$m[1]]);
        $save();

        return $json($found ? 204 : 404, null);
    }

    return $json(404, ['error' => 'not found']);
}

return $json(404, ['error' => 'not found']);
