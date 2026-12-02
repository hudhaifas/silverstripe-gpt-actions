<?php

namespace GptActions\Security;

use GptActions\Model\GPTKey;

use SilverStripe\Control\HTTPRequest;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Security\Security;

/**
 * GPTAuthenticator is a utility class for authenticating API requests to GPT endpoints.
 *
 * It supports Bearer token authorization via the Authorization header and, when `allow_query_key` is on, the `key` query string.
 * If a valid key is found and is linked to a Member, it sets the current user context.
 */
class GPTKeyAuthenticator {

    use Configurable;

    /**
     * @config
     * Also read the key from `?key=`, for connectors that cannot send an Authorization header.
     * Off by default: a key in the URL ends up in access logs and Referer headers.
     */
    private static $allow_query_key = false;

    /**
     * Validates the API key from the given request.
     *
     * Accepts a Bearer token (`Authorization: Bearer <token>`). A key in the query string would end up in access
     * logs and Referer headers, so `?key=` is read only when `allow_query_key` is turned on.
     *
     * If valid, optionally sets the authenticated Member via SilverStripe's Security::setCurrentUser().
     *
     * @param HTTPRequest $request
     * @return bool True if authentication succeeds; false otherwise.
     */
    public static function authenticate(HTTPRequest $request): bool {
        $authHeader = $request->getHeader('Authorization');
        $token = null;

        // Extract token from Authorization header
        if ($authHeader && str_starts_with($authHeader, 'Bearer ')) {
            $token = trim(substr($authHeader, 7));
        } elseif (static::config()->get('allow_query_key')) {
            $token = trim((string) $request->getVar('key'));
        }

if ($token) {
            $key = GPTKey::get()->filter([
                'KeyHash' => GPTKey::hashKey($token),
                'IsActive' => true,
            ])->first();

            if ($key && $key->isValid()) {
                // Set the current user context if linked
                if ($key->OwnerID && $key->Owner()) {
                    Security::setCurrentUser($key->Owner());
                }

                return true;
            }
        }

        return false;
    }
}
