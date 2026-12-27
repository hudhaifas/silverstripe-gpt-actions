<?php

namespace GptActions\Tests;

use GptActions\Controller\MCPController;
use GptActions\Mcp\Caller;
use GptActions\Model\GPTKey;
use GptActions\Security\GPTKeyAuthenticator;
use GptActions\Tests\MCPControllerTest\AdminTool;
use GptActions\Tests\MCPControllerTest\EchoTool;
use GptActions\Tests\MCPControllerTest\UndeclaredTool;
use GptActions\Util\GPTActionRegistry;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Core\Config\Config;
use SilverStripe\Dev\FunctionalTest;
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
        ]);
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
        return $this->mainSession->sendRequest('POST', $url, [], array_filter($headers + [
            'Content-Type' => 'application/json',
            'Authorization' => $key ? "Bearer $key" : null,
        ]), null, json_encode(['jsonrpc' => '2.0', 'id' => 7, 'method' => $method, 'params' => $params]));
    }

    private function rpc(?string $key, string $method, array $params = [], string $url = 'mcp'): array
    {
        return json_decode($this->send($key, $method, $params, $url)->getBody(), true);
    }

    private function names(?string $key): array
    {
        return array_column($this->rpc($key, 'tools/list')['result']['tools'], 'name');
    }

    public function testEveryRequestNeedsAKey(): void
    {
        $this->key('off', null, ['IsActive' => false]);
        $this->key('old', null, ['ExpiresAt' => '2001-01-01 00:00:00']);
        foreach ([null, 'wrong', 'off', 'old'] as $key) {
            $response = $this->send($key, 'initialize');
            $this->assertSame(401, $response->getStatusCode(), (string) $key);
            $this->assertNotEmpty($response->getHeader('WWW-Authenticate'));
            $this->assertSame(7, json_decode($response->getBody(), true)['id']);
        }
        $this->assertSame(200, $this->send($this->key('new', null, ['ExpiresAt' => '2999-01-01 00:00:00']), 'initialize')->getStatusCode());
    }

    public function testTheSiteSaysWhoItIsByConfiguration(): void
    {
        foreach (['mcp', 'mcp/call'] as $url) {
            $result = $this->rpc($this->key("k-$url"), 'initialize', [], $url)['result'];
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

    public function testLevels(): void
    {
        $admin = $this->key('admin', 'ADMIN');
        $editor = $this->key('editor', 'CMS_ACCESS_CMSMain');

        // A key acts as no one unless the site says otherwise, so not even an administrator's key has their tools
        $this->assertSame(['Echo', 'Undeclared'], $this->names($admin));
        $this->assertSame(-32602, $this->rpc($admin, 'tools/call', ['name' => 'AdminOnly'])['error']['code']);
        $this->assertNull($this->rpc($admin, 'tools/call', ['name' => 'Echo', 'arguments' => ['Text' => 'x']])['result']['structuredContent']['Member']);

        Config::modify()->set(GPTKeyAuthenticator::class, 'run_as_key_owner', true);
        $this->assertSame(['Echo', 'AdminOnly', 'Undeclared'], $this->names($admin));
        $this->assertSame('done', $this->rpc($admin, 'tools/call', ['name' => 'AdminOnly'])['result']['content'][0]['text']);
        $this->assertSame(['Echo', 'Undeclared'], $this->names($editor));
        $this->assertSame(-32602, $this->rpc($editor, 'tools/call', ['name' => 'AdminOnly'])['error']['code']);
        $this->assertNotNull($this->rpc($editor, 'tools/call', ['name' => 'Echo', 'arguments' => ['Text' => 'x']])['result']['structuredContent']['Member']);

        // The site may keep any tool for administrators, and the public list never has theirs
        Config::modify()->set(GPTActionRegistry::class, 'admin_only', ['Echo']);
        $this->assertSame(['Undeclared'], $this->names($editor));
        $this->assertSame(['Undeclared'], array_column(json_decode($this->get('mcp/manifest')->getBody(), true)['tools'], 'name'));

        $this->assertNull(Security::getCurrentUser());
        $this->assertNull(Caller::key());
    }

    public function testHintsAndSchema(): void
    {
        $tools = array_column($this->rpc($this->key('k'), 'tools/list')['result']['tools'], null, 'name');
        $this->assertTrue($tools['Echo']['annotations']['readOnlyHint']);
        $this->assertFalse($tools['Undeclared']['annotations']['readOnlyHint'], 'a tool that does not say changes data');
        $this->assertSame(['Text'], $tools['Echo']['inputSchema']['required']);
        $this->assertArrayNotHasKey('required', $tools['Echo']['inputSchema']['properties']['Text']);
    }

    public function testArgumentsAreCheckedBeforeTheToolRuns(): void
    {
        $key = $this->key('k');
        $call = fn(array $args) => $this->rpc($key, 'tools/call', ['name' => 'Echo', 'arguments' => $args])['result'];
        $this->assertSame(3, $call(['Text' => 'x', 'Times' => '3'])['structuredContent']['Times']);
        foreach ([[], ['Text' => 5], ['Text' => 'x', 'Times' => 99], ['Text' => 'x', 'Other' => 1]] as $bad) {
            $this->assertTrue($call($bad)['isError'], json_encode($bad));
        }
        $this->assertStringContainsString('Other', $call(['Text' => 'x', 'Other' => 1])['content'][0]['text']);
    }

    public function testOnlyWhatIsMeantForPeopleIsTold(): void
    {
        $key = $this->key('k');
        $say = fn(string $text) => $this->rpc($key, 'tools/call', ['name' => 'Echo', 'arguments' => ['Text' => $text]])['result'];
        $this->assertSame('You may not see this record.', $say('refuse')['content'][0]['text']);
        $this->assertSame('The tool failed.', $say('break')['content'][0]['text']);
    }

    public function testRefusesWhatIsNotAnMcpRequest(): void
    {
        $key = $this->key('k');
        $this->assertSame(405, $this->get('mcp')->getStatusCode());
        $this->assertSame(415, $this->send($key, 'ping', [], 'mcp', ['Content-Type' => 'text/plain'])->getStatusCode());
        $this->assertSame(403, $this->send($key, 'ping', [], 'mcp', ['Origin' => 'https://evil.example', 'Host' => 'stamps.example'])->getStatusCode());
        Config::modify()->set(MCPController::class, 'max_body_bytes', 20);
        $this->assertSame(413, $this->send($key, 'ping')->getStatusCode());
    }
}
