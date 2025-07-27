<?php

namespace GptActions\Security;

use GptActions\Model\GPTKey;

use SilverStripe\Control\HTTPRequest;
use SilverStripe\Security\Security;

/**
 * GPTAuthenticator is a utility class for authenticating API requests to GPT endpoints.
 *
 * It supports Bearer token authorization via the Authorization header and optional fallback via the `key` query string.
 * If a valid key is found and is linked to a Member, it sets the current user context.
 */
class GPTKeyAuthenticator {

    /**
     * Validates the API key from the given request.
     *
     * Supports:
     * - Bearer tokens via `Authorization: Bearer <token>`
     * - Query string fallback via `?key=...` (useful for testing in browsers or curl)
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
        }

        // Fallback: token passed as ?key=xxx
        if (!$token) {
            $token = $request->getVar('key');
        }

        if ($token) {
            $key = GPTKey::get()->filter([
                'Key' => $token,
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
