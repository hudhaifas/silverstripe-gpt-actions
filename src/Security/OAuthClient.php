<?php

namespace GptActions\Security;

use InvalidArgumentException;
use SilverStripe\Core\Injector\Injector;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;

/**
 * An assistant that asks to be connected: its name, and the addresses the member may be sent back to. None is stored, as its
 * client_id says it all:
 *
 * - an https URL, whose JSON document names them (Client ID Metadata Documents, what Claude and ChatGPT use), or
 * - "dcr." and the two themselves, given out by register() (RFC 7591). Anyone may register, so a signature would prove
 *   nothing: the member sees the name and the host, and decides.
 */
class OAuthClient
{
    private const REGISTERED = 'dcr.';
    private const MAX_ID = 4096;
    private const MAX_DOCUMENT = 16384;
    private const TIMEOUT = 5;

    /** @throws InvalidArgumentException when it can't be one, with the reason */
    private function __construct(public readonly string $name, public readonly array $redirects)
    {
        if (!$redirects || count($redirects) > 20 || array_filter($redirects, fn($uri) => !self::isRedirect($uri))) {
            throw new InvalidArgumentException('redirect_uris must list 1 to 20 https addresses, or http on localhost.');
        }
    }

    /** @throws InvalidArgumentException when the client_id names no client */
    public static function find(string $id): self
    {
        if (strlen($id) > self::MAX_ID) {
            throw new InvalidArgumentException('The client_id is too long.');
        }
        if (str_starts_with($id, self::REGISTERED)) {
            $said = json_decode((string) base64_decode(strtr(substr($id, strlen(self::REGISTERED)), '-_', '+/')), true);

            return self::from($said['n'] ?? null, $said['r'] ?? null);
        }
        $url = parse_url($id) ?: [];
        if (($url['scheme'] ?? '') !== 'https' || trim($url['path'] ?? '', '/') === '' || array_intersect_key($url, ['fragment' => 1, 'user' => 1, 'pass' => 1])) {
            throw new InvalidArgumentException('The application is not registered.');
        }
        $said = self::fetch($id);
        if (($said['client_id'] ?? null) !== $id) {
            throw new InvalidArgumentException('The application\'s document could not be read, or doesn\'t name its own address as client_id.');
        }

        return self::from($said['client_name'] ?? null, $said['redirect_uris'] ?? null, $url['host']);
    }

    /**
     * What the registration endpoint answers.
     *
     * @throws InvalidArgumentException
     */
    public static function register(array $asked): array
    {
        $client = self::from($asked['client_name'] ?? null, $asked['redirect_uris'] ?? null);
        $id = self::REGISTERED . self::encode(json_encode(['n' => $client->name, 'r' => $client->redirects], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        if (strlen($id) > self::MAX_ID) {
            throw new InvalidArgumentException('The registration is too long.');
        }

        return [
            'client_id' => $id,
            'client_name' => $client->name,
            'redirect_uris' => $client->redirects,
            'token_endpoint_auth_method' => 'none',
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
        ];
    }

    /** base64url */
    public static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function from(mixed $name, mixed $redirects, string $unnamed = 'MCP client'): self
    {
        $name = is_string($name) ? trim(strip_tags($name)) : '';

        return new self(mb_substr($name !== '' ? $name : $unnamed, 0, 80), is_array($redirects) ? array_values($redirects) : []);
    }

    /** https, or http to the member's own computer for a desktop application */
    private static function isRedirect(mixed $uri): bool
    {
        $url = is_string($uri) && strlen($uri) <= 2000 ? parse_url($uri) : false;

        return $url && !empty($url['host']) && !isset($url['fragment']) && (
            ($url['scheme'] ?? '') === 'https'
            || (($url['scheme'] ?? '') === 'http' && in_array($url['host'], ['localhost', '127.0.0.1', '[::1]'], true))
        );
    }

    /** The JSON at an address someone else chose: never from inside our own network, nor anything long or slow */
    private static function fetch(string $url): ?array
    {
        $http = Injector::inst()->get(NoPrivateNetworkHttpClient::class, true, [HttpClient::create()]);
        $body = '';
        try {
            $response = $http->request('GET', $url, [
                'headers' => ['Accept' => 'application/json', 'User-Agent' => 'silverstripe-mcp'],
                'max_redirects' => 0,
                'timeout' => self::TIMEOUT,
                'max_duration' => self::TIMEOUT,
            ]);
            if ($response->getStatusCode() !== 200) {
                return null;
            }
            foreach ($http->stream($response) as $chunk) {
                $body .= $chunk->getContent();
                if (strlen($body) > self::MAX_DOCUMENT) {
                    $response->cancel();

                    return null;
                }
            }
        } catch (ExceptionInterface) {
            return null;
        }
        $document = json_decode($body, true);

        return is_array($document) ? $document : null;
    }
}
