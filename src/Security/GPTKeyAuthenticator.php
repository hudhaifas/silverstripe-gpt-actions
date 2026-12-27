<?php

namespace GptActions\Security;

use GptActions\Mcp\Grant;
use GptActions\Model\GPTKey;

use SilverStripe\Control\HTTPRequest;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\Security\Security;

/**
 * GPTAuthenticator is a utility class for authenticating API requests to GPT endpoints.
 *
 * It supports Bearer token authorization via the Authorization header and, when `allow_query_key` is on, the `key` query string.
 * If a valid key is found and is linked to a Member, it sets the current user context.
 */
class GPTKeyAuthenticator {

    use Configurable;
    use Injectable;

    /**
     * @config
     * Also read the key from `?key=`, for connectors that cannot send an Authorization header.
     * Off by default: a key in the URL ends up in access logs and Referer headers.
     */
    private static $allow_query_key = false;

    /**
     * @config
     * Whether an MCP call made with a key acts as the key's owner, with all the owner's rights. Off by default: the key
     * says who may call, and its tools read what any visitor may. Turn it on where the tools need a member (a blog's
     * author), and give the key to a member who has only the rights they need.
     */
    private static $run_as_key_owner = false;

    /**
     * Validates the API key from the given request, and makes its owner, if any, the current user.
     *
     * @deprecated It knows nothing of levels, or of an owner who may no longer sign in: use grantFor()
     *
     * @param HTTPRequest $request
     * @return bool True if authentication succeeds; false otherwise.
     */
    public static function authenticate(HTTPRequest $request): bool {
        $key = static::keyFor($request);

        if ($key && $key->Owner()->exists()) {
            Security::setCurrentUser($key->Owner());
        }

        return (bool) $key;
    }

    /**
     * The valid key the request carries, or null.
     *
     * Accepts a Bearer token (`Authorization: Bearer <token>`). A key in the query string would end up in access
     * logs and Referer headers, so `?key=` is read only when `allow_query_key` is turned on.
     */
    public static function keyFor(HTTPRequest $request): ?GPTKey {
        $authHeader = $request->getHeader('Authorization');
        $token = null;

        if ($authHeader && str_starts_with($authHeader, 'Bearer ')) {
            $token = trim(substr($authHeader, 7));
        } elseif (static::config()->get('allow_query_key')) {
            $token = $request->getVar('key');
        }

        if (!is_string($token) || $token === '') {
            return null;
        }

        $key = GPTKey::get()->filter([
            'KeyHash' => GPTKey::hashKey($token),
            'IsActive' => true,
        ])->first();

        return $key && $key->isValid() ? $key : null;
    }

    /**
     * What an MCP request may do, by the token or key it carries, or null when it carries no valid one. A link acts for the
     * member who made it. A key made in the CMS acts for its owner with `run_as_key_owner`, if it has one, else for no one.
     */
    public function grantFor(HTTPRequest $request): ?Grant {
        $key = static::linkFor($request) ?? static::keyFor($request);
        if (!$key) {
            return null;
        }
        $owner = null;
        if ($key->isLink() || ($key->OwnerID && static::config()->get('run_as_key_owner'))) {
            $owner = $key->activeOwner();
            if (!$owner) {
                return null;
            }
        }

        return new Grant($owner, $key->Access === 'Write', $key);
    }

    /**
     * The link whose access token the request carries, in its header only, or null.
     */
    private static function linkFor(HTTPRequest $request): ?GPTKey {
        $header = (string) $request->getHeader('Authorization');
        if (!str_starts_with($header, 'Bearer ')) {
            return null;
        }
        $now = DBDatetime::now()->getTimestamp();
        $link = GPTKey::get()->filter([
            'OAuthAccessHash' => GPTKey::hashKey(trim(substr($header, 7))),
            'OAuthExpires:GreaterThan' => date('Y-m-d H:i:s', $now),
        ])->first();
        if (!$link || !$link->isValid()) {
            return null;
        }
        // Shown to the member; to the quarter of an hour, so a busy assistant doesn't write on every call
        if ((int) strtotime((string) $link->OAuthLastUsed) < $now - 900) {
            $link->swap(['OAuthLastUsed' => date('Y-m-d H:i:s', $now)]);
        }

        return $link;
    }
}
