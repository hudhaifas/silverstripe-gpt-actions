<?php

namespace GptActions\Util;

use SilverStripe\Core\Injector\Injectable;
use SilverStripe\SiteConfig\SiteConfig;
use Throwable;

/**
 * GPTAnalytics
 *
 * A utility class for sending custom events to Google Analytics 4 (GA4) using the Measurement Protocol.
 *
 * This class supports:
 * - Tracking GPT-related events (e.g., GPT action calls)
 * - Optional, non-blocking tracking via shutdown functions
 * - Configurable tracking using values from SiteConfig:
 *   - GPTAnalyticsMeasurementID: GA4 Measurement ID (G-XXXXXXX)
 *   - GPTAnalyticsAPISecret: Secret key required for Measurement Protocol
 *
 * Usage:
 * - Call `GPTAnalytics::trackEvent()` directly for immediate tracking (blocking).
 * - Use `GPTAnalytics::trackEventOnShutdown()` to defer tracking until after the response is sent.
 *
 * Note:
 * - Events are only sent if both Measurement ID and API Secret are configured.
 * - A unique client ID is generated per request for grouping/reporting.
 */
class GPTAnalytics {
    use Injectable;

    /**
     * Registers a shutdown function to track a GA4 event after the HTTP response is sent.
     *
     * This is useful to avoid blocking the response to the client with analytics logic.
     * Can be safely used even if the request results in an error or early return.
     *
     * @param string $eventName   The name of the event to track (e.g., 'gpt_action_called')
     * @param array  $eventParams Additional parameters to include in the event (e.g., ['success' => true])
     */
    public static function trackEventOnShutdown(string $eventName, array $eventParams = []): void {
        register_shutdown_function(function () use ($eventName, $eventParams) {
            try {
                self::trackEvent($eventName, $eventParams);
            } catch (Throwable) {
                // The caller has its answer: what isn't measured must not become an error
            }
        });
    }

    /**
     * Sends a custom event to Google Analytics 4 Measurement Protocol.
     *
     * @param string $eventName   The name of the GA4 event (e.g. 'gpt_action_called').
     * @param array $eventParams  Additional event parameters (e.g. action name, success).
     * @return bool               True if successfully sent (204 response), false otherwise.
     */
    public static function trackEvent($eventName, $eventParams = []): bool {
        $config = SiteConfig::current_site_config();

        $measurementId = $config->GPTAnalyticsMeasurementID;
        $apiSecret = $config->GPTAnalyticsAPISecret;

        if (!$measurementId || !$apiSecret) {
            return false;
        }

        // Generate a consistent client ID based on request fingerprint
        $clientId = self::generateClientID();

        $url = "https://www.google-analytics.com/mp/collect?measurement_id={$measurementId}&api_secret={$apiSecret}";

        $payload = [
            'client_id' => $clientId,
            'events' => [[
                'name' => $eventName,
                'params' => $eventParams
            ]]
        ];

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        return $httpCode === 204;
    }

    /**
     * Generates a consistent fingerprint-based client ID for GA4 tracking.
     *
     * This helps group GPT usage per user/session across events.
     *
     * @return string
     */
    public static function generateClientID(): string {
        $userAgent = $_SERVER['HTTP_USER_AGENT'] ?? '';
        $ip = $_SERVER['REMOTE_ADDR'] ?? '';
        $apiKey = $_SERVER['HTTP_AUTHORIZATION'] ?? '';

        // 16-character fingerprint hash for session-level grouping
        return substr(hash('sha256', $userAgent . $ip . $apiKey), 0, 16);
    }
}
