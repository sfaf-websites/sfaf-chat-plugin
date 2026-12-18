<?php
/**
 * EXPLICIT PROMPT CACHE (1.37.4).
 *
 * WHY. The part of every request that is the same all day (the prompt, the special
 * instructions, the curated knowledge and the contact section, about 16,000 tokens)
 * was left to Google's implicit cache in 1.37.3. Google calls that cache
 * "opportunistic" with "no guaranteed retention window", and it needs requests with
 * the same start "close together in time". At our traffic it hit about one question
 * in ten. An explicit cache is created once, named, and used by every question until
 * it expires, so the stable part is never sent or read again in full.
 *
 * HOW. The stable text goes into a cachedContents object as its systemInstruction,
 * with a one-hour lifetime (TTL). Each question names it ("cachedContent") and sends
 * only what changes, in the visitor's latest message (see the endpoint's
 * CONTEXT_OPEN). A cache with under EXTEND_BELOW left is extended by an hour, so
 * it lives while the chat is in use and lapses about an hour after the last question.
 * The cache is tied to a signature of the model, the key and the stable text, so a
 * new prompt, knowledge base, special instructions, team list or model makes a new
 * one on the next question, and the old one is deleted.
 *
 * NEVER A BROKEN ANSWER. Anything that goes wrong (Google refuses to create it, the
 * free tier doesn't allow it, the text is too short, a cache disappears) means the
 * question is sent the 1.37.3 way, whole, and nothing is shown to the visitor. A
 * failed creation waits COOLDOWN before trying again. The setting on the General
 * screen turns it off ("Implicit only").
 *
 * COST (Google's price list, read 2026-12-08, gemini-3.6-flash): cached input
 * $0.075 per million tokens instead of $0.75, and storage $0.50 per million tokens per
 * hour ($0.15 and $1.00 from January 1, 2027). For ~16,000 tokens that is under a
 * cent per hour the cache is alive, and it saves about a cent on every question.
 *
 * STORED: option sfaf_chat_prompt_cache, not autoloaded: the cache's name (an id at
 * Google), model, signature, expiry and the last error (time and HTTP status). Never
 * the key, never any text.
 *
 * ONE CACHE PER PROFILE (1.37.6). Each profile's stable part differs (its knowledge,
 * its rules, its contact section), so each has its own cache, option, lock and
 * cooldown: the default's under the names above, another's with "__slug" added
 * (SFAF_Chat_Profiles::option()). Saving a profile resets its cache (reset()).
 */
if ( ! defined( 'ABSPATH' ) ) exit;

class SFAF_Chat_Prompt_Cache {

    const OPTION       = 'sfaf_chat_prompt_cache';
    const LOCK         = 'sfaf_chat_prompt_cache_lock';
    const COOLDOWN_KEY = 'sfaf_chat_prompt_cache_cooldown';

    const TTL          = 3600;   // seconds a new or extended cache lives
    const EXTEND_BELOW = 900;    // extend when less than this is left
    const MIN_LEFT     = 120;    // never name a cache with less than this left
    const COOLDOWN     = 900;    // after a failed creation, implicit for this long
    const LOCK_SECONDS = 30;

    // Google's minimum for a cache on Gemini 3 models is 4,096 tokens. At about four
    // characters a token, shorter text is never worth a try.
    const MIN_CHARS = 16384;

    const CREATE_TIMEOUT = 15;
    const EXTEND_TIMEOUT = 3;

    /** This profile's option, lock and cooldown names (1.37.6). */
    public static function option( $slug = null ) {
        return SFAF_Chat_Profiles::option( self::OPTION, $slug );
    }

    private static function lock_key() {
        return SFAF_Chat_Profiles::option( self::LOCK );
    }

    private static function cooldown_key() {
        return SFAF_Chat_Profiles::option( self::COOLDOWN_KEY );
    }

    /**
     * Start this profile's cache again (1.37.6): its settings changed, or it was deleted.
     * The cache at Google is deleted without waiting; the next question makes a new one.
     */
    public static function reset( $slug ) {
        $name = SFAF_Chat_Profiles::option( self::OPTION, $slug );
        $s    = get_option( $name, array() );
        if ( is_array( $s ) && ! empty( $s['name'] ) ) {
            $key = trim( (string) SFAF_Chat_Credentials::get( 'api_key' ) );
            if ( '' !== $key ) {
                $api_base = rtrim( (string) apply_filters( 'sfaf_chat_api_base', 'https://generativelanguage.googleapis.com/v1beta' ), '/' );
                self::delete_remote( $api_base, $key, (string) $s['name'] );
            }
            unset( $s['name'], $s['sig'], $s['expires'] );
            update_option( $name, $s, false );
        }
        delete_transient( SFAF_Chat_Profiles::option( self::COOLDOWN_KEY, $slug ) );
    }

    /** Whether the General screen asks for it. Default on. */
    public static function wanted() {
        return 'implicit' !== SFAF_Chat_Settings::get( 'prompt_cache' );
    }

    public static function state() {
        $s = get_option( self::option(), array() );
        return is_array( $s ) ? $s : array();
    }

    /** What the cache is tied to: the model, the key (as a keyed hash) and the text. */
    public static function signature( $model, $key, $text ) {
        return hash( 'sha256', $model . "\0" . hash_hmac( 'sha256', (string) $key, wp_salt( 'auth' ) ) . "\0" . $text );
    }

    /**
     * The name of a live cache holding $text for $model, creating or extending it as
     * needed, or null when the question should go the implicit way.
     *
     * @return array{name:?string, created:bool}
     */
    public static function name_for( $api_base, $key, $model, $text ) {
        $none = array( 'name' => null, 'created' => false );
        if ( ! self::wanted() || strlen( $text ) < self::MIN_CHARS ) {
            return $none;
        }
        $sig = self::signature( $model, $key, $text );
        $s   = self::state();
        $now = time();

        if ( ( $s['sig'] ?? '' ) === $sig && ! empty( $s['name'] ) && (int) ( $s['expires'] ?? 0 ) - $now > self::MIN_LEFT ) {
            if ( (int) $s['expires'] - $now < self::EXTEND_BELOW ) {
                self::extend( $api_base, $key, $s );
            }
            return array( 'name' => (string) $s['name'], 'created' => false );
        }

        if ( get_transient( self::cooldown_key() ) || get_transient( self::lock_key() ) ) {
            return $none;   // a failure is cooling down, or another question is creating it
        }
        set_transient( self::lock_key(), 1, self::LOCK_SECONDS );

        $reply = wp_remote_post( $api_base . '/cachedContents', array(
            'timeout' => self::CREATE_TIMEOUT,
            'headers' => array( 'Content-Type' => 'application/json', 'x-goog-api-key' => $key ),
            'body'    => wp_json_encode( array(
                'model'             => 'models/' . $model,
                'displayName'       => SFAF_Chat_Profiles::is_default() ? 'sfaf-chat' : 'sfaf-chat-' . SFAF_Chat_Profiles::current_slug(),
                'systemInstruction' => array( 'parts' => array( array( 'text' => $text ) ) ),
                'ttl'               => self::TTL . 's',
            ) ),
        ) );
        delete_transient( self::lock_key() );

        $http = is_wp_error( $reply ) ? 0 : (int) wp_remote_retrieve_response_code( $reply );
        $body = 200 === $http ? json_decode( (string) wp_remote_retrieve_body( $reply ), true ) : null;
        $name = is_array( $body ) && is_string( $body['name'] ?? null ) && 0 === strpos( $body['name'], 'cachedContents/' ) ? $body['name'] : '';
        if ( '' === $name ) {
            set_transient( self::cooldown_key(), 1, self::COOLDOWN );
            update_option( self::option(), array_merge( $s, array( 'error' => array( 'at' => $now, 'http' => $http, 'what' => 'create' ) ) ), false );
            return $none;
        }

        // The old cache, made for other text, goes now rather than in an hour.
        if ( ! empty( $s['name'] ) && $s['name'] !== $name ) {
            self::delete_remote( $api_base, $key, (string) $s['name'] );
        }
        update_option( self::option(), array(
            'name'    => $name,
            'model'   => $model,
            'sig'     => $sig,
            'chars'   => strlen( $text ),
            'created' => $now,
            'expires' => self::expiry( $body, $now ),
            'error'   => $s['error'] ?? null,
        ), false );
        return array( 'name' => $name, 'created' => true );
    }

    /** Google's expireTime when it gives one, else now + TTL. */
    private static function expiry( $body, $now ) {
        $t = is_array( $body ) && is_string( $body['expireTime'] ?? null ) ? strtotime( $body['expireTime'] ) : false;
        return $t && $t > $now ? (int) $t : $now + self::TTL;
    }

    /** Another hour. A failure changes nothing: the cache is used until it runs out. */
    private static function extend( $api_base, $key, array $s ) {
        $reply = wp_remote_request( $api_base . '/' . $s['name'], array(
            'method'  => 'PATCH',
            'timeout' => self::EXTEND_TIMEOUT,
            'headers' => array( 'Content-Type' => 'application/json', 'x-goog-api-key' => $key ),
            'body'    => wp_json_encode( array( 'ttl' => self::TTL . 's' ) ),
        ) );
        if ( ! is_wp_error( $reply ) && 200 === (int) wp_remote_retrieve_response_code( $reply ) ) {
            $body         = json_decode( (string) wp_remote_retrieve_body( $reply ), true );
            $s['expires'] = self::expiry( $body, time() );
            update_option( self::option(), $s, false );
        }
    }

    /** Best effort, without waiting for the answer. */
    private static function delete_remote( $api_base, $key, $name ) {
        wp_remote_request( $api_base . '/' . $name, array(
            'method'   => 'DELETE',
            'timeout'  => 2,
            'blocking' => false,
            'headers'  => array( 'x-goog-api-key' => $key ),
        ) );
    }

    /**
     * Google said a question's cache is gone or not ours (a new key, deleted, expired
     * early). Forget it; the next question makes a new one. No cooldown: this is not
     * a failure to create.
     */
    public static function forget( $http ) {
        $s = self::state();
        unset( $s['name'], $s['sig'], $s['expires'] );
        $s['error'] = array( 'at' => time(), 'http' => (int) $http, 'what' => 'use' );
        update_option( self::option(), $s, false );
    }

    /**
     * Is this failed reply about the cache, rather than about the request? Google names
     * the cached content in such errors ("CachedContent not found (or permission
     * denied)"). Only a 400, 403 or 404 counts; a 429 or 5xx is retried as usual.
     */
    public static function is_cache_error( $reply, $http ) {
        if ( ! in_array( (int) $http, array( 400, 403, 404 ), true ) || is_wp_error( $reply ) ) {
            return false;
        }
        return 1 === preg_match( '/cached[\s_]?content/i', (string) wp_remote_retrieve_body( $reply ) );
    }

    /** For the General screen: one line, plain words. */
    public static function status_line() {
        if ( ! self::wanted() ) {
            return 'Off: implicit caching only.';
        }
        $s   = self::state();
        $now = time();
        $out = ! empty( $s['name'] ) && (int) ( $s['expires'] ?? 0 ) > $now
            ? sprintf( 'Active until %s Pacific (%s characters cached).', wp_date( 'g:i a', (int) $s['expires'], SFAF_Chat_Core::timezone() ), number_format_i18n( (int) ( $s['chars'] ?? 0 ) ) )
            : 'No cache right now. The next question creates one.';
        if ( ! empty( $s['error'] ) && (int) ( $s['error']['at'] ?? 0 ) > $now - DAY_IN_SECONDS ) {
            $out .= sprintf( ' Last problem: %s at %s (HTTP %d); those questions were sent whole.',
                'create' === ( $s['error']['what'] ?? '' ) ? 'Google did not create the cache' : 'Google did not accept the cache',
                wp_date( 'g:i a', (int) $s['error']['at'], SFAF_Chat_Core::timezone() ), (int) ( $s['error']['http'] ?? 0 ) );
        }
        return $out;
    }
}
