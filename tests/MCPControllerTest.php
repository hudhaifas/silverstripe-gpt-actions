<?php

namespace GptActions\Tests;

use GptActions\Controller\MCPController;
use GptActions\Mcp\Grant;
use GptActions\Model\GPTKey;
use GptActions\Security\GPTKeyAuthenticator;
use GptActions\Tests\MCPControllerTest\AdminTool;
use GptActions\Tests\MCPControllerTest\BrokenMetrics;
use GptActions\Tests\MCPControllerTest\EchoTool;
use GptActions\Tests\MCPControllerTest\RenameGroupTool;
use GptActions\Tests\MCPControllerTest\UndeclaredTool;
use GptActions\Tests\MCPControllerTest\WriteTool;
use GptActions\Util\GPTActionRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use RuntimeException;
use SilverStripe\Control\Director;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\FunctionalTest;
use SilverStripe\Security\Group;
use SilverStripe\Security\Member;
use SilverStripe\Security\Security;

class MCPControllerTest extends FunctionalTest
{
    protected $usesDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->logOut();
        Config::modify()->set(GPTActionRegistry::class, 'available_actions', [
            'Echo' => EchoTool::class,
            'AdminOnly' => AdminTool::class,
            'Undeclared' => UndeclaredTool::class,
            'Change' => WriteTool::class,
            'AdminChange' => WriteTool::class,
        ]);
        Config::modify()->set(GPTActionRegistry::class, 'admin_only', ['AdminChange']);
        // The site's own line of configuration, ahead of the CMS's catch-all
        Config::modify()->set(Director::class, 'rules', ['mcp//$Action' => MCPController::class] + Director::config()->get('rules'));
        WriteTool::$runs = 0;
        Config::modify()->set(MCPController::class, 'server_name', 'stamps');
        Config::modify()->set(MCPController::class, 'server_title', 'Stamp collectors');
        Config::modify()->set(MCPController::class, 'instructions', 'A site about stamps.');
        Config::modify()->set(GPTKeyAuthenticator::class, 'allow_query_key', false);
        Config::modify()->set(GPTKeyAuthenticator::class, 'run_as_key_owner', false);
    }

    private function key(string $plain, ?string $permission = null, array $fields = []): string
    {
        $owner = $permission ? $this->createMemberWithPermission($permission) : null;
        GPTKey::create($fields + ['Title' => $plain, 'Key' => $plain, 'IsActive' => true, 'OwnerID' => $owner?->ID ?? 0])->write();

        return $plain;
    }

    private function send(?string $key, string $method, array $params = [], string $url = 'mcp', array $headers = []): HTTPResponse
    {
        return $this->postRaw($url, $key, json_encode(['jsonrpc' => '2.0', 'id' => 7, 'method' => $method, 'params' => (object) $params]), $headers);
    }

    private function postRaw(string $url, ?string $key, string $body, array $headers = []): HTTPResponse
    {
        return $this->mainSession->sendRequest('POST', $url, [], array_filter($headers + [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json, text/event-stream',
            'Authorization' => $key ? "Bearer $key" : null,
        ]), null, $body);
    }

    private function rpc(?string $key, string $method, array $params = [], string $url = 'mcp'): array
    {
        return json_decode($this->send($key, $method, $params, $url)->getBody(), true);
    }

    private function names(?string $key): array
    {
        return array_column($this->rpc($key, 'tools/list')['result']['tools'], 'name');
    }

    private function tool(?string $key, string $name, array $arguments = []): array
    {
        return $this->rpc($key, 'tools/call', ['name' => $name, 'arguments' => (object) $arguments]);
    }

    private const START = ['protocolVersion' => '2025-11-25', 'clientInfo' => ['name' => 'test', 'version' => '1']];

    public function testEveryRequestNeedsAKey(): void
    {
        $this->key('off', null, ['IsActive' => false]);
        $this->key('old', null, ['ExpiresAt' => '2001-01-01 00:00:00']);
        // Whoever is signed in to the site in this browser lends the request nothing
        $this->logInWithPermission('ADMIN');
        foreach ([null, 'wrong', 'off', 'old'] as $key) {
            $response = $this->send($key, 'tools/call', ['name' => 'Change']);
            $this->assertSame(401, $response->getStatusCode(), (string) $key);
            $this->assertNotEmpty($response->getHeader('WWW-Authenticate'));
        }
        $this->assertSame(0, WriteTool::$runs);
        $key = $this->key('new', null, ['ExpiresAt' => '2999-01-01 00:00:00']);
        $this->assertSame(200, $this->send($key, 'tools/list')->getStatusCode());
        $this->assertNull($this->tool($key, 'Echo', ['Text' => 'x'])['result']['structuredContent']['Member']);
        $this->assertSame(['Echo'], $this->names($key));
    }

    public function testTheSiteSaysWhoItIsByConfiguration(): void
    {
        foreach (['mcp', 'mcp/call'] as $url) {
            $result = $this->rpc($this->key("k-$url"), 'initialize', self::START + ['capabilities' => (object) []], $url)['result'];
            $this->assertSame('stamps', $result['serverInfo']['name']);
            $this->assertSame('Stamp collectors', $result['serverInfo']['title']);
            $this->assertSame('A site about stamps.', $result['instructions']);
        }
    }

    public function testQueryKeyOnlyWhenTurnedOn(): void
    {
        $key = $this->key('k');
        $this->assertSame(401, $this->send(null, 'ping', [], "mcp/call?key=$key")->getStatusCode());
        Config::modify()->set(GPTKeyAuthenticator::class, 'allow_query_key', true);
        $this->assertSame(200, $this->send(null, 'ping', [], "mcp/call?key=$key")->getStatusCode());
    }

    /** @return array[] the key's owner, its access, whether it acts as its owner, and every tool it has */
    public static function provideLevels(): array
    {
        return [
            'a read key' => [null, 'Read', true, ['Echo']],
            'a key made without saying' => [null, null, true, ['Echo']],
            'a write key of no one' => [null, 'Write', true, ['Echo', 'Undeclared', 'Change']],
            'an editor who may read' => ['CMS_ACCESS_CMSMain', 'Read', true, ['Echo']],
            'an editor who may write' => ['CMS_ACCESS_CMSMain', 'Write', true, ['Echo', 'Undeclared', 'Change']],
            'an administrator who may read' => ['ADMIN', 'Read', true, ['Echo', 'AdminOnly']],
            'an administrator who may write' => ['ADMIN', 'Write', true, ['Echo', 'AdminOnly', 'Undeclared', 'Change', 'AdminChange']],
            'an administrator\'s key that acts as no one' => ['ADMIN', 'Write', false, ['Echo', 'Undeclared', 'Change']],
        ];
    }

    #[DataProvider('provideLevels')]
    public function testLevels(?string $permission, ?string $access, bool $asOwner, array $expected): void
    {
        Config::modify()->set(GPTKeyAuthenticator::class, 'run_as_key_owner', $asOwner);
        $key = $this->key('k', $permission, $access ? ['Access' => $access] : []);

        $this->assertSame($expected, $this->names($key));
        foreach (['AdminOnly', 'Undeclared', 'Change', 'AdminChange'] as $name) {
            $before = WriteTool::$runs;
            $answer = $this->tool($key, $name);
            if (in_array($name, $expected, true)) {
                $this->assertFalse($answer['result']['isError'], $name);
            } else {
                $this->assertSame(-32602, $answer['error']['code'], $name);
                $this->assertSame($before, WriteTool::$runs, $name);
            }
        }
        $this->assertNull(Security::getCurrentUser());
        $this->assertNull(Grant::current());
    }

    public function testEachKeyActsAsItsOwnMember(): void
    {
        Config::modify()->set(GPTKeyAuthenticator::class, 'run_as_key_owner', true);
        foreach (['a' => 'ADMIN', 'b' => 'CMS_ACCESS_CMSMain'] as $key => $permission) {
            $this->key($key, $permission);
            $member = $this->tool($key, 'Echo', ['Text' => 'x'])['result']['structuredContent']['Member'];
            $this->assertSame(GPTKey::get()->find('Title', $key)->OwnerID, $member);
        }
    }

    public function testAGrantInsideAnotherPutsItBack(): void
    {
        $outer = new Grant();
        $outer->act(function () use ($outer) {
            try {
                (new Grant(null, true))->act(fn() => throw new RuntimeException());
            } catch (RuntimeException) {
            }
            $this->assertSame($outer, Grant::current());
        });
        $this->assertNull(Grant::current());
    }

    public function testBrokenMetricsDoNotFailTheCall(): void
    {
        MCPController::add_extension(BrokenMetrics::class);
        try {
            $this->assertFalse($this->tool($this->key('k', null, ['Access' => 'Write']), 'Change')['result']['isError']);
        } finally {
            MCPController::remove_extension(BrokenMetrics::class);
        }
        $this->assertSame(1, WriteTool::$runs);
    }

    public function testAKeyEndsWithItsMember(): void
    {
        $this->key('k', 'CMS_ACCESS_CMSMain', ['Access' => 'Write']);
        $status = fn() => $this->send('k', 'tools/list')->getStatusCode();
        $owner = Member::get()->byID(GPTKey::get()->find('Title', 'k')->OwnerID);
        $owner->LockedOutUntil = '2999-01-01 00:00:00';
        $owner->write();
        $this->assertSame(200, $status(), 'its owner is only a note while it acts as no one');

        Config::modify()->set(GPTKeyAuthenticator::class, 'run_as_key_owner', true);
        $this->assertSame(401, $status());
        $owner->LockedOutUntil = null;
        $owner->write();
        $this->assertSame(200, $status());
        $owner->delete();
        $this->assertSame(401, $status());
    }

    public function testAToolChecksItsOwnRecord(): void
    {
        Config::modify()->set(GPTKeyAuthenticator::class, 'run_as_key_owner', true);
        Config::modify()->merge(GPTActionRegistry::class, 'available_actions', ['RenameGroup' => RenameGroupTool::class]);
        $group = Group::create(['Title' => 'Old']);
        $group->write();
        $rename = fn(string $key) => $this->tool($key, 'RenameGroup', ['ID' => $group->ID, 'Title' => $key])['result'];

        $this->assertTrue($rename($this->key('nobody', null, ['Access' => 'Write']))['isError']);
        $this->assertSame('Old', Group::get()->byID($group->ID)->Title);
        $answer = $rename($this->key('admin', 'ADMIN', ['Access' => 'Write']));
        $this->assertFalse($answer['isError'], json_encode($answer));
        $this->assertSame('admin', Group::get()->byID($group->ID)->Title);
    }

    public function testAFailureBeforeTheToolsSaysNothing(): void
    {
        Injector::inst()->registerService(new class extends GPTKeyAuthenticator {
            public function grantFor(HTTPRequest $request): ?Grant
            {
                throw new RuntimeException('SELECT secret');
            }
        }, GPTKeyAuthenticator::class);
        $log = new class extends AbstractLogger {
            public string $text = '';
            public function log($level, $message, array $context = []): void
            {
                $this->text .= $message . json_encode($context);
            }
        };
        Injector::inst()->registerService($log, LoggerInterface::class);

        $response = $this->send('k', 'tools/list');
        $this->assertSame(500, $response->getStatusCode());
        $this->assertStringNotContainsString('secret', $response->getBody());
        $this->assertStringContainsString('RuntimeException', $log->text);
        $this->assertStringNotContainsString('secret', $log->text);
    }

    public function testThePublicListHasNoAdministratorsTools(): void
    {
        $tools = json_decode($this->get('mcp/manifest')->getBody(), true)['tools'];
        $this->assertSame(['Echo', 'Undeclared', 'Change'], array_column($tools, 'name'));
    }

    public function testTheGetEndpointOnlyReadsWhatAnyoneMay(): void
    {
        Config::modify()->set(GPTKeyAuthenticator::class, 'run_as_key_owner', true);
        $key = $this->key('k', 'ADMIN', ['Access' => 'Write']);
        $get = fn(string $url) => $this->get($url, null, ['Authorization' => "Bearer $key"]);

        $answer = json_decode($get('gpt/action/Echo?Text=x&Times=3')->getBody(), true)['result'];
        $this->assertSame(['Text' => 'x', 'Times' => 3, 'Member' => null], $answer);
        foreach (['AdminOnly', 'Undeclared', 'Change', 'AdminChange'] as $name) {
            $this->assertSame(404, $get("gpt/action/$name")->getStatusCode(), $name);
        }
        $this->assertSame(0, WriteTool::$runs);
        $this->assertSame(500, $get('gpt/action/Echo?Text=x&Times=99')->getStatusCode());
        $this->assertStringNotContainsString('secret', $get('gpt/action/Echo?Text=break')->getBody());

        $paths = json_decode($this->get('gpt/openapi')->getBody(), true)['paths'];
        $this->assertSame(['/gpt/action/Echo'], array_keys($paths));
    }

    public function testHintsAndSchema(): void
    {
        $tools = array_column($this->rpc($this->key('k', null, ['Access' => 'Write']), 'tools/list')['result']['tools'], null, 'name');
        $this->assertTrue($tools['Echo']['annotations']['readOnlyHint']);
        // What a tool doesn't say isn't claimed
        $this->assertSame(['title' => 'Undeclared', 'readOnlyHint' => false], $tools['Undeclared']['annotations']);
        $this->assertFalse($tools['Change']['annotations']['destructiveHint']);
        $this->assertTrue($tools['Change']['annotations']['openWorldHint']);

        $schema = $tools['Echo']['inputSchema'];
        $this->assertSame(['Text'], $schema['required']);
        $this->assertArrayNotHasKey('required', $schema['properties']['Text']);
        $this->assertSame(['City'], $schema['properties']['Place']['required']);
        $this->assertSame(['oneOf'], array_keys($schema['properties']['Any']));
        $this->assertSame('string', $schema['properties']['Note']['type']);
    }

    public function testArgumentsAreCheckedAgainstTheListedSchema(): void
    {
        $key = $this->key('k');
        foreach ([
            ['Times' => 3], ['Any' => 5], ['Any' => true], ['Size' => 2], ['Note' => 'x'], ['Place' => ['City' => 'x', 'Floor' => 3]], ['Code' => 5], ['Code' => 'AB'], ['Place' => ['City' => 'x', 'Tags' => []]],
        ] as $good) {
            $answer = $this->tool($key, 'Echo', ['Text' => 'x'] + $good);
            $this->assertSame(current($good), $answer['result']['structuredContent'][key($good)] ?? $answer);
        }
        foreach ([
            ['Text' => 'x', 'Any' => 'x'], ['Text' => 'x', 'Size' => 3], ['Text' => 'x', 'Note' => 1], ['Text' => 'x', 'Place' => ['City' => 'x', 'Floor' => 'top']],
            [], ['Text' => 5], ['Text' => 'x', 'Times' => 99], ['Text' => 'x', 'Other' => 1], ['Text' => 'x', 'Code' => 'ab'],
            ['Text' => 'x', 'Place' => []], ['Text' => 'x', 'Place' => (object) []], ['Text' => 'x', 'Place' => ['City' => 'x', 'Tags' => ['a' => 'b']]],
        ] as $bad) {
            $this->assertSame(-32602, $this->tool($key, 'Echo', $bad)['error']['code'] ?? null, json_encode($bad));
        }
    }

    public function testOnlyWhatIsMeantForPeopleIsTold(): void
    {
        $key = $this->key('k');
        foreach ([
            'refuse' => 'You may not see this record.',
            'break' => 'The tool failed.',
            'bytes' => 'The result could not be encoded.',
        ] as $text => $said) {
            $result = $this->tool($key, 'Echo', ['Text' => $text])['result'];
            $this->assertTrue($result['isError'], $text);
            $this->assertSame($said, $result['content'][0]['text']);
        }
    }

    public function testBothErasOfTheProtocol(): void
    {
        $key = $this->key('k');
        $meta = ['_meta' => [
            'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
            'io.modelcontextprotocol/clientInfo' => ['name' => 'test', 'version' => '1'],
            'io.modelcontextprotocol/clientCapabilities' => (object) [],
        ]];
        $new = fn(string $method, array $params = [], array $headers = []) => json_decode($this->send($key, $method, $params + $meta, 'mcp', $headers + [
            'MCP-Protocol-Version' => '2026-07-28',
            'Mcp-Method' => $method,
        ])->getBody(), true);
        $this->assertArrayHasKey('result', $new('server/discover'));
        $this->assertSame(['Echo'], array_column($new('tools/list')['result']['tools'], 'name'));
        // Nothing here changes while a client listens, so it isn't kept waiting
        $listen = $new('subscriptions/listen', ['notifications' => ['toolsListChanged' => true]], ['Accept' => 'application/json, text/event-stream']);
        $this->assertSame([7, -32601], [$listen['id'], $listen['error']['code']]);
        $this->assertArrayHasKey('error', $new('tools/call', ['name' => 'Change'], ['Mcp-Name' => 'Change']));
        $this->assertSame(0, WriteTool::$runs);
        $this->assertSame('2025-06-18', $this->rpc($key, 'initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => (object) []] + self::START)['result']['protocolVersion']);
    }

    public function testRefusesWhatIsNotAnMcpRequest(): void
    {
        $key = $this->key('k');
        $get = $this->get('mcp', null, ['Authorization' => "Bearer $key"]);
        $this->assertSame(405, $get->getStatusCode());
        $this->assertStringContainsString('POST', $get->getHeader('Allow'));
        $said = $this->postRaw('mcp', $key, '{"jsonrpc":"2.0","method":"notifications/initialized"}');
        $this->assertSame([202, ''], [$said->getStatusCode(), (string) $said->getBody()]);
        $this->assertStringContainsString('no-store', $said->getHeader('Cache-Control'));
        foreach ([$key, null] as $any) {
            $this->assertSame(403, $this->send($any, 'ping', [], 'mcp', ['Origin' => Director::protocolAndHost()])->getStatusCode());
        }
        foreach (['', '{', '[]', '[{"jsonrpc":"2.0","id":1,"method":"ping"}]', str_repeat('[', 5000) . str_repeat(']', 5000)] as $bad) {
            $this->assertSame(400, $this->postRaw('mcp', $key, $bad)->getStatusCode(), substr($bad, 0, 60));
        }
        Config::modify()->set(MCPController::class, 'max_body_bytes', 20);
        $this->assertSame(413, $this->send($key, 'ping')->getStatusCode());
    }
}
