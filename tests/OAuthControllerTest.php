<?php

namespace GptActions\Tests;

use GptActions\Controller\MCPController;
use GptActions\Controller\OAuthController;
use GptActions\Model\GPTKey;
use GptActions\Security\GPTKeyAuthenticator;
use GptActions\Security\OAuthClient;
use GptActions\Tests\MCPControllerTest\EchoTool;
use GptActions\Tests\MCPControllerTest\WriteTool;
use GptActions\Tests\OAuthControllerTest\BrokenLinkMetrics;
use GptActions\Tests\OAuthControllerTest\ConsentExtension;
use GptActions\Util\GPTActionRegistry;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use SilverStripe\Control\Director;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\FunctionalTest;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\Security\Member;
use SilverStripe\Security\Security;
use SilverStripe\Security\SecurityToken;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/** An assistant is connected from start to end, as Claude and ChatGPT do it */
class OAuthControllerTest extends FunctionalTest
{
    protected $usesDatabase = true;
    protected static $required_extensions = [GPTKey::class => [ConsentExtension::class]];
    protected $autoFollowRedirection = false;

    private const REDIRECT = 'https://claude.ai/api/mcp/auth_callback';
    // The example of RFC 7636
    private const VERIFIER = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
    private const CHALLENGE = 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM';

    private string $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->logOut();
        SecurityToken::enable();
        Config::modify()->set(GPTActionRegistry::class, 'available_actions', ['Echo' => EchoTool::class, 'Change' => WriteTool::class]);
        Config::modify()->set(Director::class, 'rules', [
            'mcp//$Action' => MCPController::class,
            'oauth2//$Action' => OAuthController::class,
            '.well-known//$Action/$A/$B' => OAuthController::class,
        ] + Director::config()->get('rules'));
        WriteTool::$runs = 0;
        $this->client = $this->register(['client_name' => 'Claude', 'redirect_uris' => [self::REDIRECT]])['client_id'];
    }

    private function register(array $asked): array
    {
        return $this->json($this->mainSession->sendRequest('POST', 'oauth2/register', [], ['Content-Type' => 'application/json'], null, json_encode($asked)));
    }

    private function json(HTTPResponse $response): array
    {
        return json_decode($response->getBody(), true);
    }

    private function member(string $name): Member
    {
        $member = Member::get()->find('Email', "$name@example.com") ?? Member::create(['FirstName' => $name, 'Email' => "$name@example.com"]);
        $member->Password = 'Correct-horse-battery-9';
        $member->write();

        return $member;
    }

    private function asked(array $changes = []): array
    {
        return $changes + [
            'response_type' => 'code', 'client_id' => $this->client, 'redirect_uri' => self::REDIRECT, 'state' => 'xyz',
            'code_challenge' => self::CHALLENGE, 'code_challenge_method' => 'S256', 'scope' => 'read write',
        ];
    }

    private function open(array $changes = []): HTTPResponse
    {
        return $this->get('oauth2/authorize?' . http_build_query($this->asked($changes)));
    }

    /** What the assistant is sent back with, once $member answered the page */
    private function answer(string $member, array $answer): array
    {
        $this->logInAs($this->member($member));
        $this->assertSame(200, $this->open()->getStatusCode());
        $response = $this->post('oauth2/authorize', $answer + $this->asked(['decision' => 'allow', 'member' => $this->member($member)->ID, 'SecurityID' => SecurityToken::inst()->getValue()]));
        $this->logOut();
        $this->assertStringStartsWith(self::REDIRECT . '?', (string) $response->getHeader('Location'));
        parse_str(parse_url($response->getHeader('Location'), PHP_URL_QUERY), $sent);

        return $sent;
    }

    private function exchange(string $code, array $changes = []): HTTPResponse
    {
        return $this->post('oauth2/token', $changes + [
            'grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => self::REDIRECT,
            'client_id' => $this->client, 'code_verifier' => self::VERIFIER,
        ]);
    }

    private function refresh(string $token, array $changes = []): HTTPResponse
    {
        return $this->post('oauth2/token', $changes + ['grant_type' => 'refresh_token', 'refresh_token' => $token, 'client_id' => $this->client]);
    }

    private function link(string $member, array $answer = []): array
    {
        return $this->json($this->exchange($this->answer($member, $answer)['code']));
    }

    private function mcp(?string $token, string $method = 'ping', array $params = [], string $url = 'mcp'): HTTPResponse
    {
        return $this->mainSession->sendRequest('POST', $url, [], array_filter([
            'Content-Type' => 'application/json', 'Accept' => 'application/json, text/event-stream',
            'Authorization' => $token ? "Bearer $token" : null,
        ]), null, json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => (object) $params]));
    }

    private function tool(string $token, string $name, array $arguments = []): array
    {
        return $this->json($this->mcp($token, 'tools/call', ['name' => $name, 'arguments' => (object) $arguments]));
    }

    public function testAnAssistantFindsWhereToSignInFromTheRefusal(): void
    {
        foreach (['mcp', 'mcp/call'] as $path) {
            $refused = $this->mcp(null, 'ping', [], $path);
            $this->assertSame(401, $refused->getStatusCode());
            preg_match('/resource_metadata="([^"]+)"/', $refused->getHeader('WWW-Authenticate'), $found);
            $resource = $this->json($this->get(Director::makeRelative($found[1])));
            $this->assertSame(Director::absoluteURL($path), $resource['resource']);
        }
        $this->assertStringNotContainsString('error=', $refused->getHeader('WWW-Authenticate'));
        $this->assertStringContainsString('error="invalid_token"', $this->mcp('wrong')->getHeader('WWW-Authenticate'));

        $server = $this->json($this->get('.well-known/oauth-authorization-server'));
        $this->assertSame($server['issuer'], $resource['authorization_servers'][0]);
        $this->assertSame(['S256'], $server['code_challenge_methods_supported']);
        $this->assertSame(Director::absoluteURL('oauth2/token'), $server['token_endpoint']);
    }

    public function testWithoutItsRouteNothingPointsToIt(): void
    {
        Config::modify()->set(Director::class, 'rules', ['mcp//$Action' => MCPController::class]);
        $this->assertSame('Bearer realm="mcp"', $this->mcp(null)->getHeader('WWW-Authenticate'));
    }

    public function testAMemberSignsInOnTheSitesOwnPageAndComesBack(): void
    {
        $this->member('alice');
        $login = $this->open();
        $this->assertSame(302, $login->getStatusCode());
        $this->assertStringContainsString('Security/login', $login->getHeader('Location'));
        $this->get(Director::makeRelative($login->getHeader('Location')));
        $back = $this->submitForm('MemberLoginForm_LoginForm', 'action_doLogin', ['Email' => 'alice@example.com', 'Password' => 'Correct-horse-battery-9']);
        while (str_contains((string) $back->getHeader('Location'), 'Security/')) {
            $back = $this->get(Director::makeRelative($back->getHeader('Location')));
        }
        $page = $this->get(Director::makeRelative($back->getHeader('Location')));
        $this->assertSame(200, $page->getStatusCode());
        $this->assertStringContainsString('Connect Claude to', $page->getBody());
        $this->assertStringContainsString('Signed in as alice', $page->getBody());
        $this->assertStringContainsString('name="state" value="xyz"', $page->getBody());
        $this->assertSame('DENY', $page->getHeader('X-Frame-Options'));
    }

    public function testALinkActsForItsMemberAndReadsOnlyUnlessTheyChose(): void
    {
        $sent = $this->answer('alice', []);
        $this->assertSame(['xyz', rtrim(Director::absoluteBaseURL(), '/')], [$sent['state'], $sent['iss']]);
        $read = $this->json($this->exchange($sent['code']));
        $this->assertSame('read', $read['scope']);
        $this->assertSame($this->member('alice')->ID, $this->tool($read['access_token'], 'Echo', ['Text' => 'x'])['result']['structuredContent']['Member']);
        $this->assertSame(-32602, $this->tool($read['access_token'], 'Change')['error']['code']);

        $write = $this->link('bob', ['access' => 'Write']);
        $this->assertSame('read write', $write['scope']);
        $this->assertSame($this->member('bob')->ID, $this->tool($write['access_token'], 'Echo', ['Text' => 'x'])['result']['structuredContent']['Member']);
        $this->tool($write['access_token'], 'Change');
        $this->assertSame(1, WriteTool::$runs);

        $tools = $this->json($this->mcp($write['access_token'], 'tools/list'))['result']['tools'];
        $this->assertSame([['read'], ['write']], array_map(fn($tool) => $tool['_meta']['securitySchemes'][0]['scopes'], $tools));
    }

    public function testTheSiteDecidesWhatIsOffered(): void
    {
        Config::modify()->set(OAuthController::class, 'allow_write', false);
        Config::modify()->set(OAuthController::class, 'policy_link', '/privacy');
        $this->logInAs($this->member('alice'));
        $page = $this->open()->getBody();
        $this->assertStringContainsString('value="Read" checked', $page);
        $this->assertStringNotContainsString('value="Write"', $page);
        $this->assertStringContainsString('href="/privacy"', $page);
        $tokens = $this->link('alice', ['access' => 'Write']);
        $this->assertSame('read', $tokens['scope']);
        $this->assertSame(-32602, $this->tool($tokens['access_token'], 'Change')['error']['code']);
        foreach (['oauth-authorization-server', 'oauth-protected-resource/mcp'] as $document) {
            $this->assertSame(['read'], $this->json($this->get(".well-known/$document"))['scopes_supported']);
        }
    }

    public function testAChoiceOfTheSitesOwnIsTheMembersToGiveAndTakeBack(): void
    {
        Config::modify()->set(OAuthController::class, 'consent_options', ['MayMeasure']);
        $link = fn() => GPTKey::get()->find('OwnerID', $this->member('alice')->ID);
        $this->link('alice');
        $this->assertFalse((bool) $link()->MayMeasure);
        $link()->delete();
        $this->link('alice', ['MayMeasure' => '1']);
        $this->assertTrue((bool) $link()->MayMeasure);

        $this->logInAs($this->member('alice'));
        $this->assertStringContainsString('name="option" value="MayMeasure"', $this->get('oauth2/connections')->getBody());
        $set = fn(string $option) => $this->post('oauth2/connections', ['ID' => $link()->ID, 'option' => $option, 'value' => '0', 'SecurityID' => SecurityToken::inst()->getValue()]);
        // Never another column, and never a disconnection by mistake
        $set('Access');
        $this->assertSame('Read', $link()->Access);
        $set('MayMeasure');
        $this->assertFalse((bool) $link()->MayMeasure);
        $this->assertTrue((bool) $link()->IsActive);
    }

    /** @return array[] what is asked, and the error, sent to the assistant or (400) shown to the member */
    public static function provideBadRequests(): array
    {
        return [
            'another address' => [['redirect_uri' => 'https://evil.example/cb'], 400],
            'an address that starts the same' => [['redirect_uri' => self::REDIRECT . '/x'], 400],
            'no client' => [['client_id' => 'someone'], 400],
            'a made up client' => [['client_id' => 'dcr.e30'], 400],
            'no PKCE' => [['code_challenge' => ''], 'invalid_request'],
            'plain PKCE' => [['code_challenge_method' => 'plain'], 'invalid_request'],
            'a token in the address' => [['response_type' => 'token'], 'unsupported_response_type'],
            'another server' => [['resource' => 'https://other.example/mcp'], 'invalid_target'],
        ];
    }

    #[DataProvider('provideBadRequests')]
    public function testBadRequests(array $changes, int|string $expected): void
    {
        $this->logInAs($this->member('alice'));
        $response = $this->open($changes);
        if ($expected === 400) {
            $this->assertSame(400, $response->getStatusCode());
            $this->assertNull($response->getHeader('Location'));
        } else {
            $this->assertStringStartsWith(self::REDIRECT . '?error=' . $expected, $response->getHeader('Location'));
        }
    }

    public function testASiteWithNoPageClassForSecurityStillAsks(): void
    {
        Config::modify()->set(Security::class, 'page_class', null);
        $this->logInAs($this->member('alice'));
        $this->assertStringContainsString('Connect Claude to', $this->open()->getBody());
    }

    public function testNothingIsGivenWithoutTheMembersAnswer(): void
    {
        $this->assertSame('access_denied', $this->answer('alice', ['decision' => 'deny'])['error']);
        $this->logInAs($this->member('alice'));
        $this->assertSame(400, $this->post('oauth2/authorize', $this->asked(['decision' => 'allow', 'member' => $this->member('alice')->ID, 'SecurityID' => 'forged']))->getStatusCode());
        // Alice read the page, and Bob signed in before it was sent
        $asked = $this->asked(['decision' => 'allow', 'member' => $this->member('alice')->ID, 'SecurityID' => SecurityToken::inst()->getValue()]);
        $this->logInAs($this->member('bob'));
        $this->assertSame(400, $this->post('oauth2/authorize', $asked)->getStatusCode());
        $this->assertSame(0, GPTKey::get()->count());
    }

    public function testACodeIsForItsClientAndOnce(): void
    {
        foreach ([['code_verifier' => str_replace('d', 'e', self::VERIFIER)], ['client_id' => 'dcr.other'], ['redirect_uri' => 'https://claude.ai/']] as $wrong) {
            $code = $this->answer('alice', [])['code'];
            $this->assertSame(400, $this->exchange($code, $wrong)->getStatusCode());
            $this->assertSame(400, $this->exchange($code)->getStatusCode(), 'a wrong try spends it');
        }
        $code = $this->answer('alice', [])['code'];
        $this->assertSame(200, $this->exchange($code)->getStatusCode());
        $this->assertSame(400, $this->exchange($code)->getStatusCode());

        $code = $this->answer('alice', [])['code'];
        DBDatetime::withFixedNow(DBDatetime::now()->getTimestamp() + 301, fn() => $this->assertSame(400, $this->exchange($code)->getStatusCode()));
    }

    public function testTokensAreReplacedAndExpire(): void
    {
        $first = $this->link('alice');
        $this->assertSame(400, $this->refresh($first['refresh_token'], ['client_id' => 'dcr.other'])->getStatusCode());
        $second = $this->json($this->refresh($first['refresh_token']));
        $this->assertSame(401, $this->mcp($first['access_token'])->getStatusCode());
        $this->assertSame(200, $this->mcp($second['access_token'])->getStatusCode());
        DBDatetime::withFixedNow(DBDatetime::now()->getTimestamp() + 3601, function () use ($second) {
            $this->assertSame(401, $this->mcp($second['access_token'])->getStatusCode());
            $this->assertSame(200, $this->refresh($second['refresh_token'])->getStatusCode());
        });
    }

    public function testAUsedRefreshTokenEndsTheLink(): void
    {
        foreach ([1, 2] as $rotations) {
            $used = $current = $this->link('alice');
            for ($i = 0; $i < $rotations; $i++) {
                $current = $this->json($this->refresh($current['refresh_token']));
            }
            $this->assertSame(200, $this->mcp($current['access_token'])->getStatusCode());
            $this->assertSame(400, $this->refresh($used['refresh_token'])->getStatusCode());
            $this->assertSame(401, $this->mcp($current['access_token'])->getStatusCode());
            $this->assertSame(400, $this->refresh($current['refresh_token'])->getStatusCode());
        }
    }

    /** One that amlineage.com gave before tokens had a family */
    public function testAnOlderRefreshTokenIsTakenOnce(): void
    {
        $tokens = $this->link('alice');
        GPTKey::get()->first()->swap(['OAuthRefreshHash' => GPTKey::hashKey('older'), 'OAuthFamilyHash' => null]);
        $new = $this->refresh('older');
        $this->assertSame(200, $new->getStatusCode());
        $this->assertSame(200, $this->refresh($this->json($new)['refresh_token'])->getStatusCode());
        $this->assertSame(400, $this->refresh('older')->getStatusCode());
    }

    public function testAVerifierIsLongEnough(): void
    {
        foreach (['abc', str_repeat('a', 42), str_repeat('a', 129), str_repeat('a', 43) . '+', str_repeat('a', 43) . "\n"] as $verifier) {
            $code = $this->answer('alice', ['code_challenge' => OAuthClient::encode(hash('sha256', $verifier, true))])['code'];
            $this->assertSame(400, $this->exchange($code, ['code_verifier' => $verifier])->getStatusCode(), $verifier);
        }
    }

    public function testAFailingExtensionDoesNotLoseTheTokens(): void
    {
        OAuthController::add_extension(BrokenLinkMetrics::class);
        try {
            $tokens = $this->link('alice');
            $this->assertSame(200, $this->mcp($tokens['access_token'])->getStatusCode());
            $this->assertSame(200, $this->post('oauth2/revoke', ['token' => $tokens['access_token']])->getStatusCode());
        } finally {
            OAuthController::remove_extension(BrokenLinkMetrics::class);
        }
    }

    public function testATokenIsNotAKey(): void
    {
        Config::modify()->set(GPTKeyAuthenticator::class, 'allow_query_key', true);
        $token = $this->link('alice')['access_token'];
        $this->assertSame(401, $this->mcp(null, 'ping', [], "mcp?key=$token")->getStatusCode());
        $this->assertSame(401, $this->get('gpt/action/Echo?Text=x', null, ['Authorization' => "Bearer $token"])->getStatusCode());
    }

    public function testDisconnecting(): void
    {
        $alice = $this->link('alice');
        $bob = $this->link('bob');
        $id = GPTKey::get()->find('OwnerID', $this->member('alice')->ID)->ID;
        $disconnect = fn() => $this->post('oauth2/connections', ['ID' => $id, 'SecurityID' => SecurityToken::inst()->getValue()]);

        // Only their own
        $this->logInAs($this->member('bob'));
        $disconnect();
        $this->assertSame(200, $this->mcp($alice['access_token'])->getStatusCode());

        $this->logInAs($this->member('alice'));
        $this->assertStringContainsString('Claude', $this->get('oauth2/connections')->getBody());
        $disconnect();
        $this->assertStringContainsString('No assistant', $this->get('oauth2/connections')->getBody());
        $this->assertSame(401, $this->mcp($alice['access_token'])->getStatusCode());
        $this->assertSame(400, $this->refresh($alice['refresh_token'])->getStatusCode());

        // The assistant gives its own up
        $this->assertSame(200, $this->post('oauth2/revoke', ['token' => $bob['refresh_token']])->getStatusCode());
        $this->assertSame(401, $this->mcp($bob['access_token'])->getStatusCode());
    }

    public function testALinkEndsWithItsMember(): void
    {
        $tokens = $this->link('alice');
        $this->member('alice')->delete();
        $this->assertSame(401, $this->mcp($tokens['access_token'])->getStatusCode());
        $this->assertSame(400, $this->refresh($tokens['refresh_token'])->getStatusCode());
    }

    public function testABlockedMembersLinkStops(): void
    {
        $code = $this->answer('alice', [])['code'];
        $tokens = $this->link('alice');
        $alice = $this->member('alice');
        $alice->LockedOutUntil = '2999-01-01 00:00:00';
        $alice->write();
        $this->assertSame(401, $this->mcp($tokens['access_token'])->getStatusCode());
        $this->assertSame(400, $this->refresh($tokens['refresh_token'])->getStatusCode());
        $this->assertSame(400, $this->exchange($code)->getStatusCode());
        $this->assertSame(1, GPTKey::get()->filter('IsActive', true)->count());
    }

    public function testALinkMakesSoManyChangesAnHour(): void
    {
        Config::modify()->set(GPTKey::class, 'write_limit', 2);
        $tokens = $this->link('alice', ['access' => 'Write']);
        $token = $tokens['access_token'];
        $this->tool($token, 'Change');
        $this->tool($token, 'Change');
        $refused = $this->tool($token, 'Change')['result'];
        $this->assertTrue($refused['isError']);
        $this->assertStringContainsString('2 changes an hour', $refused['content'][0]['text']);
        $this->assertSame(2, WriteTool::$runs);
        $this->assertArrayNotHasKey('isError', array_filter($this->tool($token, 'Echo', ['Text' => 'x'])['result']));
        DBDatetime::withFixedNow(DBDatetime::now()->getTimestamp() + 3601, function () use ($tokens) {
            // A tool that says which list it changes counts each item, and nothing is changed past the limit
            $token = $this->json($this->refresh($tokens['refresh_token']))['access_token'];
            $this->assertTrue($this->tool($token, 'Change', ['Items' => [1, 2, 3]])['result']['isError']);
            $this->tool($token, 'Change', ['Items' => [1, 2]]);
            $this->assertSame(3, WriteTool::$runs);
            $this->assertTrue($this->tool($token, 'Change')['result']['isError']);
        });
    }

    public function testRegistration(): void
    {
        $this->assertArrayHasKey('error', $this->register(['redirect_uris' => ['http://evil.example/cb']]));
        $this->assertArrayHasKey('error', $this->register(['client_name' => 'x']));
        $client = OAuthClient::find($this->register(['client_name' => '<b>كلود</b>', 'redirect_uris' => ['http://localhost:9/cb']])['client_id']);
        $this->assertSame(['كلود', ['http://localhost:9/cb']], [$client->name, $client->redirects]);
    }

    /** Each is read as claude.ai's by one parser or another, or as no address at all */
    public function testAnAddressThatCouldBeAnothersIsRefused(): void
    {
        $this->logInAs($this->member('alice'));
        foreach (['https://evil.example\\@claude.ai/cb', 'https://evil.example@claude.ai/cb', 'https://claude.ai\\.evil.example/cb', "https://claude.ai\t.evil.example/cb",
            "https://claude.ai/cb\n", 'https://claude.ai /cb', 'https:\\\\claude.ai/cb', 'https:/claude.ai/cb', 'https://claude.ai%2F.evil.example/cb', 'https://claude.ai/cb#x',
            'https://claude.ai/كلود', 'javascript:alert(1)', 'http://localhost.evil.example/cb', 'http://localhost@evil.example/cb'] as $uri) {
            $this->assertArrayHasKey('error', $this->register(['client_name' => 'Claude', 'redirect_uris' => [$uri]]), $uri);
            // Nor by a client_id written by hand
            $id = 'dcr.' . OAuthClient::encode(json_encode(['n' => 'Claude', 'r' => [$uri]]));
            $response = $this->open(['client_id' => $id, 'redirect_uri' => $uri]);
            $this->assertSame([400, null], [$response->getStatusCode(), $response->getHeader('Location')], $uri);
        }
        foreach ([self::REDIRECT, 'https://chatgpt.com/connector/oauth/aB-1_2', 'https://x.example:8443/cb?a=b&c=%20', 'http://127.0.0.1:33418/', 'http://[::1]:9/cb', 'http://localhost/cb'] as $uri) {
            $this->assertArrayHasKey('client_id', $this->register(['redirect_uris' => [$uri]]), $uri);
        }
    }

    public function testAClientMayBeADocument(): void
    {
        $url = 'https://claude.ai/oauth/client.json';
        $answer = fn(string $body, int $status = 200) => Injector::inst()->registerService(
            new MockHttpClient(new MockResponse($body, ['http_code' => $status])),
            NoPrivateNetworkHttpClient::class
        );
        $answer(json_encode(['client_id' => $url, 'client_name' => 'Claude', 'redirect_uris' => [self::REDIRECT]]));
        $this->assertSame([self::REDIRECT], OAuthClient::find($url)->redirects);
        foreach ([['{"client_id":"https://other.example/x"}', 200], [str_repeat(' ', 20000) . '{}', 200], ['{}', 302], ['no', 200]] as $bad) {
            $answer(...$bad);
            try {
                OAuthClient::find($url);
                $this->fail('It was taken: ' . trim($bad[0]));
            } catch (InvalidArgumentException) {
            }
        }
    }

    public function testADocumentIsNeverFetchedFromInside(): void
    {
        $reached = false;
        $inside = new MockHttpClient(function () use (&$reached) {
            $reached = true;

            return new MockResponse('{}');
        });
        Injector::inst()->registerService(new NoPrivateNetworkHttpClient($inside), NoPrivateNetworkHttpClient::class);
        foreach (['127.0.0.1', '10.0.0.1', '169.254.169.254', '100.127.0.1', '[::1]', 'localhost'] as $host) {
            try {
                OAuthClient::find("https://$host/client.json");
                $this->fail("$host was taken");
            } catch (InvalidArgumentException) {
            }
        }
        $this->assertFalse($reached);
    }
}
