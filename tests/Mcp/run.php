<?php
// phpcs:disable PSR1.Files.SideEffects -- Standalone executable test script.
/**
 * Plain-PHP tests for McpProtocol (no composer install, no Silverstripe):
 *
 *   php tests/Mcp/run.php
 */

require __DIR__ . '/../../src/Mcp/McpProtocol.php';

$tools = [
    [
        'name' => 'GetPersonByID',
        'description' => 'x',
        'inputSchema' => ['type' => 'object', 'properties' => ['PersonID' => ['type' => 'integer']]],
    ],
    ['name' => 'Fatal', 'description' => 'x', 'inputSchema' => ['type' => 'object']],
    ['name' => 'Bad', 'description' => 'x', 'inputSchema' => ['type' => 'object']],
    ['name' => 'Boom', 'description' => 'x', 'inputSchema' => ['type' => 'object', 'properties' => new stdClass()]],
];
$calls = [];
$caller = function (string $name, array $args) use (&$calls) {
    $calls[] = [$name, $args];
    if ($name === 'Fatal') {
        return (function (int $x) {
            return $x;
        })('not a number');
    }
    if ($name === 'Bad') {
        return ['x' => "\xB1\x31"];
    }
    if ($name === 'Boom') {
        throw new Exception('Person not found or not public.');
    }
    return ['ID' => $args['PersonID'] ?? 0, 'FormalName' => 'علي'];
};
$p = new \GptActions\Mcp\McpProtocol($tools, $caller, ['name' => 't', 'version' => '1']);

$fail = 0;
function check(string $name, bool $ok, $detail = null)
{
    global $fail;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . "\n";
    if (!$ok) {
        $fail++;
        if ($detail !== null) {
            echo '     ' . json_encode($detail, JSON_UNESCAPED_UNICODE) . "\n";
        }
    }
}
function rpc($method, $params = [], $id = 1)
{
    $m = ['jsonrpc' => '2.0', 'method' => $method, 'params' => $params];
    if ($id !== null) {
        $m['id'] = $id;
    }
    return $m;
}

// initialize: version negotiation, spec capabilities, no tool list, open without a key
[$s, $r] = $p->handle(rpc('initialize', ['protocolVersion' => '2025-03-26']), false);
check('initialize works without a key', $s === 200 && $r['result']['protocolVersion'] === '2025-03-26', $r);
check(
    'initialize capabilities.tools is an object',
    isset($r['result']['capabilities']['tools'])
        && !isset($r['result']['capabilities']['supportsExecuteCall']),
    $r
);
check('initialize does not leak the tool list', !isset($r['result']['tools']), $r);
[$s, $r] = $p->handle(rpc('initialize', ['protocolVersion' => '1999-01-01']), false);
check(
    'initialize falls back to the latest version',
    $r['result']['protocolVersion'] === \GptActions\Mcp\McpProtocol::LATEST_VERSION,
    $r
);

// auth
[$s, $r] = $p->handle(rpc('tools/list'), false);
check('tools/list needs the key (401)', $s === 401 && $r['error']['code'] === -32001 && $r['id'] === 1, [$s, $r]);
[$s, $r] = $p->handle(rpc('tools/call', ['name' => 'GetPersonByID', 'arguments' => ['PersonID' => 1]]), false);
check('tools/call needs the key and does not run the tool', $s === 401 && $calls === [], [$s, $calls]);
[$s, $r] = $p->handle(rpc('ping'), false);
check('ping is open and returns {}', $s === 200 && $r['result'] instanceof stdClass, $r);

// notifications
[$s, $r] = $p->handle(rpc('notifications/initialized', [], null), true);
check('notification gets 202 and no body', $s === 202 && $r === null, [$s, $r]);
[$s, $r] = $p->handle(rpc('notifications/initialized', [], null), false);
check('notifications/initialized is accepted without a key', $s === 202, [$s, $r]);

// tools
[$s, $r] = $p->handle(rpc('tools/list'), true);
check('tools/list returns the tools', $s === 200 && count($r['result']['tools']) === 4, $r);

[$s, $r] = $p->handle(rpc('tools/call', ['name' => 'GetPersonByID', 'arguments' => ['PersonID' => 7]], 'abc'), true);
$res = $r['result'] ?? [];
check(
    'tools/call wraps the result in content[]',
    ($res['content'][0]['type'] ?? '') === 'text'
        && ($res['isError'] ?? null) === false,
    $r
);
check(
    'tools/call text is the JSON result (Arabic kept)',
    strpos($res['content'][0]['text'] ?? '', 'علي') !== false,
    $r
);
check('tools/call adds structuredContent for an object', ($res['structuredContent']['ID'] ?? null) === 7, $r);
check('string ids are echoed back', $r['id'] === 'abc', $r);
check('the tool received the arguments', end($calls) === ['GetPersonByID', ['PersonID' => 7]], $calls);

[$s, $r] = $p->handle(rpc('tools/call', ['name' => 'GetPersonByID']), true);
check('missing arguments are treated as {}', $s === 200 && isset($r['result']), $r);

[$s, $r] = $p->handle(rpc('tools/call', ['name' => 'Boom', 'arguments' => []]), true);
check(
    'a failing tool is a result with isError, HTTP 200',
    $s === 200
        && $r['result']['isError'] === true
        && !isset($r['error']),
    $r
);
check(
    'the tool error text is returned',
    ($r['result']['content'][0]['text'] ?? '') === 'Person not found or not public.',
    $r
);

[$s, $r] = $p->handle(rpc('tools/call', ['name' => 'Nope', 'arguments' => []]), true);
check('an unknown tool is -32602', ($r['error']['code'] ?? 0) === -32602, $r);
[$s, $r] = $p->handle(rpc('tools/call', ['arguments' => []]), true);
check('a missing tool name is -32602', ($r['error']['code'] ?? 0) === -32602, $r);
[$s, $r] = $p->handle(rpc('tools/call', ['name' => 'GetPersonByID', 'arguments' => [1, 2]]), true);
check('list arguments are rejected', ($r['error']['code'] ?? 0) === -32602, $r);

// a PHP Error and unencodable output are tool errors, not a 500 for the whole request
[$s, $r] = $p->handle(rpc('tools/call', ['name' => 'Fatal', 'arguments' => []]), true);
check(
    'a PHP Error in a tool is isError with a generic message',
    $s === 200
        && $r['result']['isError'] === true
        && $r['result']['content'][0]['text'] === 'The tool failed.',
    $r
);
[$s, $r] = $p->handle([rpc('tools/call', ['name' => 'Fatal', 'arguments' => []], 1), rpc('ping', [], 2)], true);
check('a PHP Error does not take down the batch', $s === 200 && count($r) === 2, $r);
[$s, $r] = $p->handle(rpc('tools/call', ['name' => 'Bad', 'arguments' => []]), true);
check(
    'invalid UTF-8 output is isError, not an empty success',
    $r['result']['isError'] === true
        && !isset($r['result']['structuredContent']),
    $r
);
[$s, $r] = $p->handle(array_fill(0, \GptActions\Mcp\McpProtocol::MAX_BATCH + 1, rpc('ping')), true);
check('an oversized batch is rejected', $s === 400, [$s]);
[$s, $r] = $p->handle(['jsonrpc' => '2.0', 'method' => 'ping', 'id' => 1.5], true);
check('a float id is not echoed in the error', $s === 400 && $r['id'] === null, $r);

// legacy call style and unknown methods
[$s, $r] = $p->handle(rpc('GetPersonByID', ['PersonID' => 9]), true);
check('legacy: method name as tool name still returns the raw result', ($r['result']['ID'] ?? null) === 9, $r);
[$s, $r] = $p->handle(rpc('does/not/exist'), true);
check('an unknown method is -32601', ($r['error']['code'] ?? 0) === -32601, $r);

// malformed
check('empty body is invalid', $p->handle([], true)[0] === 400);
check('a scalar body is invalid', $p->handle('x', true)[0] === 400);
[$s, $r] = $p->handle(['method' => 'ping', 'id' => 1], true);
check('missing jsonrpc is invalid', $s === 400 && $r['error']['code'] === -32600, $r);
[$s, $r] = $p->handle(['jsonrpc' => '2.0', 'method' => 'ping', 'id' => [1]], true);
check('an array id is invalid', $s === 400, $r);

// batch
[$s, $r] = $p->handle([rpc('ping', [], 1), rpc('notifications/initialized', [], null), rpc('tools/list', [], 2)], true);
check('batch answers requests and skips notifications', $s === 200 && count($r) === 2 && $r[1]['id'] === 2, $r);
[$s, $r] = $p->handle([rpc('notifications/initialized', [], null)], true);
check('a batch of only notifications is 202', $s === 202 && $r === null, [$s, $r]);
[$s, $r] = $p->handle([rpc('tools/list', [], 1)], false);
check('a batch without a key is 401', $s === 401, [$s, $r]);

// Versioned transport and explicit null IDs.
[$s, $r] = $p->handle(rpc('ping'), true, '2025-06-18');
check('2025-06-18 single request succeeds', $s === 200);
foreach (['', '2024-11-05', 'not-a-version'] as $version) {
    [$s, $r] = $p->handle(rpc('ping'), true, $version);
    check('unsupported header rejected: ' . $version, $s === 400 && $r['error']['code'] === -32600);
}
[$s, $r] = $p->handle([rpc('ping')], true, '2025-06-18');
check('2025-06-18 rejects batches', $s === 400 && $r['error']['code'] === -32600);
[$s, $r] = $p->handle([rpc('ping')], true, '2025-03-26');
check('2025-03-26 retains batches', $s === 200 && count($r) === 1);
foreach (\GptActions\Mcp\McpProtocol::SUPPORTED_VERSIONS as $version) {
    [$s, $r] = $p->handle(['jsonrpc' => '2.0', 'id' => null, 'method' => 'ping'], true, $version);
    check('explicit null ID is invalid: ' . $version, $s === 400 && $r['error']['code'] === -32600);
}
[$s, $r] = $p->handle(rpc('initialize', ['protocolVersion' => '2024-11-05']), false);
check('deprecated SSE version is not negotiated', $r['result']['protocolVersion'] === \GptActions\Mcp\McpProtocol::LATEST_VERSION);

// JSON shape: empty maps must be objects, not lists
$json = json_encode($p->handle(rpc('ping'), true)[1]);
check('ping result encodes as {}', strpos($json, '"result":{}') !== false, $json);

echo $fail ? "\n$fail failed\n" : "\nall passed\n";
exit($fail ? 1 : 0);
