<?php
/**
 * CHAT PROFILES (1.37.6): separate chats for other sites (Cycle to Zero first), each
 * with its own look and content, from this one plugin. Nothing here names a site:
 * every profile is staff settings on the Profiles screen.
 *
 * THE DEFAULT PROFILE IS TODAY'S CHAT. Its settings are the options the plugin has
 * always had (sfaf_chat_appearance, sfaf_chat_starters, sfaf_chat_alerts, the welcome
 * in sfaf_chat_settings), read where they already are, so an update changes nothing
 * and the script tag on sfaf.org keeps working untouched. Another profile keeps its
 * own copy of each under the same name plus "__" and its slug (option()).
 *
 * WHICH PROFILE A REQUEST IS FOR. The widget's script tag names it in its address
 * (widget.js?profile=ctz) and the widget then adds ?profile=ctz to every call it makes.
 * It is in the address, not the body, so the CORS preflight (which has no body) is
 * judged by the same profile as the call. No slug, or one that doesn't exist: the
 * default. The default's calls carry no profile at all, exactly as before.
 *
 * NEVER TRUSTED FROM THE BROWSER. The browser names a profile and nothing else: every
 * setting is read here, on the server, for that name.
 *
 * LOCKED FOR EVERY PROFILE. Crisis replies, urgent exposure, personal-advice rules,
 * link safety, never talking about sources, the chat's voice, privacy, logging and
 * rate limits are in the base prompt and the endpoint, which every profile shares and
 * no setting here reaches. A profile's own prompt section says so to the model.
 *
 * STORED: option sfaf_chat_profiles, not autoloaded: slug => settings. The default's
 * record is there once someone saves it; until then defaults() is the default.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

class SFAF_Chat_Profiles {

    const OPTION  = 'sfaf_chat_profiles';
    const DEFAULT_SLUG = 'default';
    const MAX     = 20;

    const SLUG_RE      = '/^[a-z][a-z0-9-]{1,29}$/';
    const MAX_NAME     = 60;
    const MAX_TOPIC    = 120;
    const MAX_PATTERNS = 50;
    const MAX_ORIGINS  = 20;
    const MAX_KNOWLEDGE = 4000;
    const MAX_URL      = 500;

    // A site lane on the Profiles screen that means "the pages added by hand".
    const EXTRA_SITE = 'extra';

    // Where "Point to sfaf.org" sends a question outside the profile.
    const HOME_URL   = 'https://www.sfaf.org/';
    const HOME_LABEL = 'Visit sfaf.org';

    // The sites today's chat runs on: the default profile's, until staff change them.
    const DEFAULT_ORIGINS = array( 'https://www.sfaf.org', 'https://sfaf.org', 'https://resources.sfaf.org' );

    const OFF_TOPIC = array(
        'standard' => 'SFAF standard rules (as the main chat)',
        'point'    => 'Point to sfaf.org',
        'only'     => 'Only cover this program',
    );

    // The options that have a copy per profile. Alerts are not copied on Add.
    const PER_PROFILE = array( 'sfaf_chat_appearance', 'sfaf_chat_starters', 'sfaf_chat_alerts' );
    const COPIED      = array( 'sfaf_chat_appearance', 'sfaf_chat_starters' );

    /** The profile this request is for, by slug. Set by use(). */
    private static $current = self::DEFAULT_SLUG;

    /**
     * Everything a profile has, as the default has it today. So the default profile,
     * unsaved, is exactly the chat before 1.37.6.
     */
    public static function defaults() {
        return array(
            'name'          => 'Default',
            // Welcome
            'welcome'       => '',          // the default's is in sfaf_chat_settings
            'closures'      => true,
            // Knowledge
            'sites'         => array(),     // sources; empty = every site
            'include'       => array(),     // page address patterns; empty = all
            'exclude'       => array(),
            'use_kb'        => true,
            'knowledge'     => '',
            // Off-topic
            'off_topic'     => 'standard',
            'topic'         => '',
            // Events: 'all', 'some' (event_cats) or 'none'
            'events'        => 'all',
            'event_cats'    => array(),
            // Features
            'donate'        => true,
            'donate_url'    => '',          // '' = the knowledge base's donate page
            'contact'       => true,
            'contact_team'  => '',          // '' = the Contact screen's default recipients
            'contact_route' => 'any',       // 'any' team, or the 'default' only
            'appointments'  => true,
            'read_aloud'    => true,
            // Allowed sites
            'origins'       => self::DEFAULT_ORIGINS,
        );
    }

    /* ================================ STORAGE ============================= */

    private static function stored() {
        $raw = get_option( self::OPTION, array() );
        return is_array( $raw ) ? $raw : array();
    }

    /** Every profile, the default first, the rest by name: slug => settings. */
    public static function all() {
        $raw = self::stored();
        $out = array( self::DEFAULT_SLUG => self::complete( $raw[ self::DEFAULT_SLUG ] ?? array(), self::DEFAULT_SLUG ) );
        $rest = array();
        foreach ( $raw as $slug => $p ) {
            $slug = (string) $slug;
            if ( self::DEFAULT_SLUG !== $slug && is_array( $p ) && preg_match( self::SLUG_RE, $slug ) ) {
                $rest[ $slug ] = self::complete( $p, $slug );
            }
        }
        uasort( $rest, function ( $a, $b ) {
            return strcasecmp( $a['name'], $b['name'] );
        } );
        return $out + $rest;
    }

    /** One profile, or null when there is none by that name. */
    public static function get( $slug ) {
        $slug = (string) $slug;
        if ( self::DEFAULT_SLUG === $slug ) {
            return self::all()[ self::DEFAULT_SLUG ];
        }
        $raw = self::stored();
        return ( isset( $raw[ $slug ] ) && is_array( $raw[ $slug ] ) && preg_match( self::SLUG_RE, $slug ) )
            ? self::complete( $raw[ $slug ], $slug ) : null;
    }

    public static function exists( $slug ) {
        return null !== self::get( $slug );
    }

    /** Stored values over the defaults, every type as expected, plus the slug. */
    private static function complete( array $p, $slug ) {
        $d   = self::defaults();
        $out = array_merge( $d, array_intersect_key( $p, $d ) );
        foreach ( $d as $k => $v ) {
            if ( is_bool( $v ) ) {
                $out[ $k ] = (bool) $out[ $k ];
            } elseif ( is_array( $v ) ) {
                $out[ $k ] = array_values( array_filter( (array) $out[ $k ], 'is_scalar' ) );
            } else {
                $out[ $k ] = is_scalar( $out[ $k ] ) ? (string) $out[ $k ] : $v;
            }
        }
        if ( ! isset( self::OFF_TOPIC[ $out['off_topic'] ] ) ) {
            $out['off_topic'] = 'standard';
        }
        if ( ! in_array( $out['events'], array( 'all', 'some', 'none' ), true ) ) {
            $out['events'] = 'all';
        }
        $out['contact_route'] = 'default' === $out['contact_route'] ? 'default' : 'any';
        $out['event_cats']    = array_values( array_unique( array_map( 'intval', $out['event_cats'] ) ) );
        $out['slug']          = (string) $slug;
        if ( self::DEFAULT_SLUG === $slug && '' === trim( $out['name'] ) ) {
            $out['name'] = 'Default';
        }
        return $out;
    }

    private static function write( array $raw ) {
        update_option( self::OPTION, $raw, false );
    }

    /** Save a profile's settings (already clean, from from_input()). */
    public static function save( $slug, array $settings ) {
        $raw = self::stored();
        $d   = self::defaults();
        $raw[ (string) $slug ] = array_intersect_key( array_merge( $d, $settings ), $d );
        self::write( $raw );
        // A profile's settings make its cached prompt: the next question makes a new one.
        SFAF_Chat_Prompt_Cache::reset( (string) $slug );
    }

    /**
     * A new profile, as a copy of $from (Add copies the default): its settings, look
     * and starter questions. Not its alerts: those are dated notices for one chat.
     *
     * @return true|string An error sentence.
     */
    public static function create( $slug, $name, $from = self::DEFAULT_SLUG ) {
        $slug = strtolower( trim( (string) $slug ) );
        $name = trim( sanitize_text_field( (string) $name ) );
        if ( '' === $name ) {
            return 'Give the profile a name.';
        }
        if ( ! preg_match( self::SLUG_RE, $slug ) || self::DEFAULT_SLUG === $slug ) {
            return 'The short name must be 2 to 30 lowercase letters, numbers or hyphens, start with a letter, and not be "default".';
        }
        if ( self::exists( $slug ) ) {
            return 'There is already a profile with the short name "' . $slug . '".';
        }
        if ( count( self::all() ) >= self::MAX ) {
            return 'There can be at most ' . self::MAX . ' profiles.';
        }
        $source = self::get( $from );
        if ( null === $source ) {
            return 'The profile to copy was not found.';
        }
        $copy = $source;
        unset( $copy['slug'] );
        $copy['name'] = mb_substr( $name, 0, self::MAX_NAME );
        if ( self::DEFAULT_SLUG === $from ) {
            $copy['welcome'] = (string) SFAF_Chat_Settings::get( 'welcome' );
        }
        $raw          = self::stored();
        $raw[ $slug ] = $copy;
        self::write( $raw );

        foreach ( self::COPIED as $base ) {
            $value = get_option( self::option( $base, $from ), null );
            if ( null !== $value ) {
                update_option( self::option( $base, $slug ), $value, false );
            } else {
                delete_option( self::option( $base, $slug ) );
            }
        }
        delete_option( self::option( 'sfaf_chat_alerts', $slug ) );
        return true;
    }

    /** Delete a profile and everything it has of its own. Never the default. */
    public static function delete( $slug ) {
        $slug = (string) $slug;
        if ( self::DEFAULT_SLUG === $slug || ! self::exists( $slug ) ) {
            return false;
        }
        $raw = self::stored();
        unset( $raw[ $slug ] );
        self::write( $raw );
        foreach ( self::PER_PROFILE as $base ) {
            delete_option( self::option( $base, $slug ) );
        }
        SFAF_Chat_Prompt_Cache::reset( $slug );
        delete_option( SFAF_Chat_Prompt_Cache::option( $slug ) );
        return true;
    }

    /**
     * The option that holds $base for a profile: $base itself for the default (where it
     * always was), $base__slug for any other.
     */
    public static function option( $base, $slug = null ) {
        $slug = null === $slug ? self::$current : (string) $slug;
        return self::DEFAULT_SLUG === $slug ? (string) $base : (string) $base . '__' . $slug;
    }

    /* ============================ THIS REQUEST ============================ */

    /** Work as this profile from now on. Unknown: the default. Returns the slug used. */
    public static function use_profile( $slug ) {
        $slug          = is_string( $slug ) ? strtolower( trim( $slug ) ) : '';
        self::$current = ( '' !== $slug && self::exists( $slug ) ) ? $slug : self::DEFAULT_SLUG;
        return self::$current;
    }

    public static function current_slug() {
        return self::$current;
    }

    public static function current() {
        return self::get( self::$current ) ?? self::all()[ self::DEFAULT_SLUG ];
    }

    public static function is_default() {
        return self::DEFAULT_SLUG === self::$current;
    }

    /** The profile a REST request names in its address (?profile=), now in use. */
    public static function from_request( $request ) {
        $q = is_object( $request ) && method_exists( $request, 'get_query_params' ) ? (array) $request->get_query_params() : array();
        return self::use_profile( is_string( $q['profile'] ?? null ) ? $q['profile'] : '' );
    }

    /* ================================ ORIGINS ============================= */

    /**
     * Where this profile may run: its own list, plus this site's own origin, which on
     * production is resources.sfaf.org again and lets a local test copy talk to itself.
     */
    public static function allowed_origins( $profile = null ) {
        $p       = is_array( $profile ) ? $profile : self::current();
        $origins = array();
        foreach ( (array) $p['origins'] as $o ) {
            $o = self::clean_origin( $o );
            if ( '' !== $o ) {
                $origins[] = $o;
            }
        }
        $home = wp_parse_url( home_url() );
        if ( ! empty( $home['scheme'] ) && ! empty( $home['host'] ) ) {
            $origins[] = $home['scheme'] . '://' . $home['host'] . ( isset( $home['port'] ) ? ':' . $home['port'] : '' );
        }
        return array_values( array_unique( $origins ) );
    }

    public static function origin_allowed( $origin, $profile = null ) {
        return in_array( (string) $origin, self::allowed_origins( $profile ), true );
    }

    /**
     * "www.cycletozero.org", "https://www.cycletozero.org/" or "https://host:8443" to
     * "https://www.cycletozero.org". http:// is kept as typed (local testing). '' when
     * it isn't a site address.
     */
    public static function clean_origin( $raw ) {
        $raw = strtolower( trim( (string) $raw ) );
        if ( '' === $raw ) {
            return '';
        }
        if ( ! preg_match( '#^https?://#', $raw ) ) {
            $raw = 'https://' . $raw;
        }
        $parts = wp_parse_url( $raw );
        if ( ! is_array( $parts ) || empty( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] )
            || ! preg_match( '/^(?:[a-z0-9-]+\.)*[a-z0-9-]+$/', $parts['host'] ) ) {
            return '';
        }
        $path = (string) ( $parts['path'] ?? '' );
        if ( '' !== trim( $path, '/' ) || isset( $parts['query'] ) ) {
            return '';
        }
        return $parts['scheme'] . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '' );
    }

    /* =============================== KNOWLEDGE ============================ */

    /**
     * May this profile use this indexed page or post? Its sites (empty = all; the
     * "pages added by hand" lane covers records marked extra), then its address
     * patterns: with includes, only a page that matches one; never one that matches an
     * exclude. Patterns are those of the question sets: /x, /x/* or a full address.
     */
    public static function record_allowed( array $r, $profile = null ) {
        $p     = is_array( $profile ) ? $profile : self::current();
        $sites = (array) $p['sites'];
        if ( array() !== $sites ) {
            $lane = ! empty( $r['extra'] ) ? self::EXTRA_SITE : (string) ( $r['source'] ?? '' );
            if ( ! in_array( $lane, $sites, true ) ) {
                return false;
            }
        }
        $url = (string) ( $r['url'] ?? '' );
        if ( array() !== (array) $p['include'] ) {
            $hit = false;
            foreach ( (array) $p['include'] as $pattern ) {
                if ( SFAF_Chat_Starters::page_matches( (string) $pattern, $url ) ) {
                    $hit = true;
                    break;
                }
            }
            if ( ! $hit ) {
                return false;
            }
        }
        foreach ( (array) $p['exclude'] as $pattern ) {
            if ( SFAF_Chat_Starters::page_matches( (string) $pattern, $url ) ) {
                return false;
            }
        }
        return true;
    }

    /** Does this profile limit the pages it uses at all? */
    public static function limits_pages( $profile = null ) {
        $p = is_array( $profile ) ? $profile : self::current();
        return array() !== (array) $p['sites'] || array() !== (array) $p['include'] || array() !== (array) $p['exclude'];
    }

    /** The site lanes for the Profiles screen: source => name, then the pages added by hand. */
    public static function site_lanes() {
        $out = array();
        foreach ( SFAF_Chat_Indexer::configured_sites() as $site ) {
            if ( '' !== $site['source'] ) {
                $out[ $site['source'] ] = $site['name'] . ' (' . $site['source'] . ')';
            }
        }
        $out[ self::EXTRA_SITE ] = 'Pages added by hand (Indexing screen)';
        return $out;
    }

    /** The calendar's event categories: term id => name. Empty without the calendar. */
    public static function event_categories() {
        if ( ! taxonomy_exists( 'uc_event_category' ) ) {
            return array();
        }
        $terms = get_terms( array( 'taxonomy' => 'uc_event_category', 'hide_empty' => false ) );
        $out   = array();
        if ( is_array( $terms ) ) {
            foreach ( $terms as $t ) {
                $out[ (int) $t->term_id ] = (string) $t->name;
            }
        }
        return $out;
    }

    /**
     * Which events this profile shows: null for all, an array of category term ids,
     * or false for none.
     */
    public static function event_filter( $profile = null ) {
        $p = is_array( $profile ) ? $profile : self::current();
        if ( 'none' === $p['events'] ) {
            return false;
        }
        return 'some' === $p['events'] ? array_map( 'intval', (array) $p['event_cats'] ) : null;
    }

    /* ================================ FEATURES ============================ */

    public static function feature( $name, $profile = null ) {
        $p = is_array( $profile ) ? $profile : self::current();
        return ! empty( $p[ $name ] );
    }

    /** The welcome message for a profile, or the plugin's default greeting. */
    public static function welcome( $profile = null ) {
        $p = is_array( $profile ) ? $profile : self::current();
        if ( self::DEFAULT_SLUG === $p['slug'] ) {
            $text = trim( (string) SFAF_Chat_Settings::get( 'welcome' ) );
        } else {
            $text = trim( (string) $p['welcome'] );
        }
        return '' !== $text ? $text : SFAF_Chat_Settings::DEFAULT_WELCOME;
    }

    /** Save a welcome message for a profile (the default's stays in sfaf_chat_settings). */
    public static function save_welcome( $slug, $text ) {
        if ( self::DEFAULT_SLUG === $slug ) {
            SFAF_Chat_Settings::update( array( 'welcome' => $text ) );
            return;
        }
        $raw = self::stored();
        if ( isset( $raw[ $slug ] ) && is_array( $raw[ $slug ] ) ) {
            $raw[ $slug ]['welcome'] = (string) $text;
            self::write( $raw );
        }
    }

    /* ============================ THE SCRIPT TAG ========================== */

    /** The widget's address for a profile. The default's has no profile in it, as always. */
    public static function script_url( $slug ) {
        $url = SFAF_Chat_Widget::stable_url();
        return self::DEFAULT_SLUG === $slug ? $url : add_query_arg( 'profile', rawurlencode( $slug ), $url );
    }

    public static function embed_tag( $slug ) {
        return '<script src="' . self::script_url( $slug ) . '" defer></script>';
    }

    /* ============================== FROM THE FORM ========================= */

    /** Lines of a textarea: trimmed, no blanks. */
    private static function lines( $text ) {
        return array_values( array_filter( array_map( 'trim', explode( "\n", str_replace( "\r", '', (string) $text ) ) ), 'strlen' ) );
    }

    /**
     * A Profiles screen post to clean settings: array( 'profile' => ..., 'errors' => list ).
     * The settings come back even with errors, so what was typed goes back on the screen;
     * nothing is stored while there is an error.
     */
    public static function from_input( array $in, array $current ) {
        $errors = array();
        $p      = $current;
        unset( $p['slug'] );

        $name = trim( sanitize_text_field( (string) ( $in['name'] ?? '' ) ) );
        if ( '' === $name ) {
            $errors[] = 'Give the profile a name.';
        }
        $p['name'] = mb_substr( $name, 0, self::MAX_NAME );

        $p['closures'] = ! empty( $in['closures'] );

        // Knowledge.
        $lanes      = self::site_lanes();
        $p['sites'] = array();
        if ( 'some' === ( $in['sites_mode'] ?? 'all' ) ) {
            foreach ( (array) ( $in['sites'] ?? array() ) as $s ) {
                if ( isset( $lanes[ (string) $s ] ) ) {
                    $p['sites'][] = (string) $s;
                }
            }
            if ( array() === $p['sites'] ) {
                $errors[] = 'Choose at least one site, or "Every site".';
            }
        }
        foreach ( array( 'include' => 'Only pages', 'exclude' => 'Never pages' ) as $key => $what ) {
            $list = self::lines( $in[ $key ] ?? '' );
            foreach ( $list as $line ) {
                $why = SFAF_Chat_Starters::pattern_problem( $line );
                if ( null !== $why ) {
                    $errors[] = sprintf( '%s: the address "%s" won\'t work, because %s.', $what, $line, $why );
                }
            }
            if ( count( $list ) > self::MAX_PATTERNS ) {
                $errors[] = sprintf( '%s: at most %d addresses.', $what, self::MAX_PATTERNS );
            }
            $p[ $key ] = array_slice( $list, 0, self::MAX_PATTERNS );
        }
        $p['use_kb']    = ! empty( $in['use_kb'] );
        $knowledge      = SFAF_Chat_Core::no_em_dash( sanitize_textarea_field( (string) ( $in['knowledge'] ?? '' ) ) );
        if ( mb_strlen( $knowledge ) > self::MAX_KNOWLEDGE ) {
            $errors[] = 'The profile knowledge is longer than ' . self::MAX_KNOWLEDGE . ' characters.';
        }
        $p['knowledge'] = trim( mb_substr( $knowledge, 0, self::MAX_KNOWLEDGE ) );

        // Off-topic.
        $mode           = (string) ( $in['off_topic'] ?? 'standard' );
        $p['off_topic'] = isset( self::OFF_TOPIC[ $mode ] ) ? $mode : 'standard';
        $p['topic']     = trim( mb_substr( SFAF_Chat_Core::no_em_dash( sanitize_text_field( (string) ( $in['topic'] ?? '' ) ) ), 0, self::MAX_TOPIC ) );
        if ( 'standard' !== $p['off_topic'] && '' === $p['topic'] ) {
            $errors[] = 'Say what this chat covers (for example "Cycle to Zero, our charity bike ride"), so it can tell visitors.';
        }

        // Events.
        $events          = (string) ( $in['events'] ?? 'all' );
        $p['events']     = in_array( $events, array( 'all', 'some', 'none' ), true ) ? $events : 'all';
        $cats            = self::event_categories();
        $p['event_cats'] = array();
        foreach ( (array) ( $in['event_cats'] ?? array() ) as $id ) {
            if ( isset( $cats[ (int) $id ] ) ) {
                $p['event_cats'][] = (int) $id;
            }
        }
        if ( 'some' === $p['events'] && array() === $p['event_cats'] ) {
            $errors[] = 'Choose at least one event category, or "All events" or "No events".';
        }

        // Features.
        $p['donate']     = ! empty( $in['donate'] );
        $donate_url      = trim( (string) ( $in['donate_url'] ?? '' ) );
        $p['donate_url'] = '';
        if ( '' !== $donate_url ) {
            $clean = esc_url_raw( $donate_url, array( 'https' ) );
            if ( '' === $clean || strlen( $clean ) > self::MAX_URL || ! preg_match( '#^https://[^/\s]+\.[a-z]{2,}#i', $clean ) ) {
                $errors[] = 'The donate link must be a full https:// address.';
            } else {
                $p['donate_url'] = $clean;
            }
        }
        $p['contact']       = ! empty( $in['contact'] );
        $team               = trim( sanitize_text_field( (string) ( $in['contact_team'] ?? '' ) ) );
        $p['contact_team']  = in_array( $team, array_column( SFAF_Chat_Contact::teams_for_model(), 'team' ), true ) ? $team : '';
        $p['contact_route'] = 'default' === ( $in['contact_route'] ?? 'any' ) ? 'default' : 'any';
        $p['appointments']  = ! empty( $in['appointments'] );
        $p['read_aloud']    = ! empty( $in['read_aloud'] );

        // Allowed sites.
        $p['origins'] = array();
        foreach ( self::lines( $in['origins'] ?? '' ) as $line ) {
            $o = self::clean_origin( $line );
            if ( '' === $o ) {
                $errors[] = sprintf( 'Allowed sites: "%s" is not a site address such as www.example.org.', $line );
            } elseif ( ! in_array( $o, $p['origins'], true ) ) {
                $p['origins'][] = $o;
            }
        }
        if ( array() === $p['origins'] && self::DEFAULT_SLUG === ( $current['slug'] ?? '' ) ) {
            $errors[] = 'Allowed sites: the Default profile is the sfaf.org chat and needs at least one site.';
        }
        if ( count( $p['origins'] ) > self::MAX_ORIGINS ) {
            $errors[] = 'Allowed sites: at most ' . self::MAX_ORIGINS . '.';
        }

        return array( 'profile' => $p, 'errors' => $errors );
    }

    /* =========================== FOR THE MODEL =========================== */

    /**
     * This profile's own rules for the model, or '' when it has none to add (the
     * default, unchanged, adds nothing, which keeps its request as it was). Goes in the
     * stable part after the knowledge, so it is cached with it.
     */
    public static function prompt_section( $profile = null ) {
        $p     = is_array( $profile ) ? $profile : self::current();
        $lines = array();
        $topic = '' !== $p['topic'] ? $p['topic'] : $p['name'];

        if ( 'point' === $p['off_topic'] ) {
            $lines[] = 'This chat is about ' . $topic . ' only. Answer questions about it from the knowledge above. For any '
                . 'other question, even about another of our services, do not answer it, not even in part: reply in one or two '
                . 'short sentences that the San Francisco AIDS Foundation can help with that and our main website has more. '
                . 'Set "in_scope" to false, "flag" to "out_of_scope" and "link_id" to null; the chat adds a link to sfaf.org '
                . 'itself.';
        } elseif ( 'only' === $p['off_topic'] ) {
            $lines[] = 'This chat is about ' . $topic . ' only. Answer questions about it from the knowledge above. For any '
                . 'other question, do not answer it, not even in part: reply in one short sentence that this chat covers '
                . $topic . ' only. Set "in_scope" to false, "flag" to "out_of_scope" and "link_id" to null.';
        }
        if ( empty( $p['appointments'] ) ) {
            $lines[] = 'Booking is not available in this chat: never write the booking link "[Make an appointment](#sfaf-appointments)". '
                . 'For an appointment, give the phone number from the knowledge.';
        }
        if ( array() === $lines ) {
            return '';
        }
        $lines[] = 'These rules never change the rules for a crisis, a possible recent exposure to HIV, or a personal '
            . 'health question: those always come first, exactly as above, in every chat.';
        return "\n\n## THIS CHAT\n" . implode( "\n", array_map( function ( $l ) {
            return '- ' . $l;
        }, $lines ) );
    }

    /** Staff-written knowledge for this profile, or ''. Sent with the cached part. */
    public static function knowledge_section( $profile = null ) {
        $p = is_array( $profile ) ? $profile : self::current();
        $t = trim( (string) $p['knowledge'] );
        if ( '' === $t ) {
            return '';
        }
        return "\n\n## THIS CHAT'S KNOWLEDGE (from our staff)\n"
            . "Facts our staff wrote for this chat. Answer from them like the knowledge above; they have no page to link.\n"
            . $t;
    }

    /** Fixed text when the model gave none for a question outside the profile. */
    public static function off_topic_text( $profile = null, $lang = 'en' ) {
        $p     = is_array( $profile ) ? $profile : self::current();
        $topic = '' !== $p['topic'] ? $p['topic'] : $p['name'];
        // Spanish: REVIEW:spanish (waiting on a native speaker).
        if ( 'es' === $lang ) {
            return 'point' === $p['off_topic']
                ? 'La San Francisco AIDS Foundation puede ayudarte con eso. Encontrarás más información en nuestro sitio web principal.'
                : 'Este chat trata solo sobre ' . $topic . '.';
        }
        return 'point' === $p['off_topic']
            ? 'The San Francisco AIDS Foundation can help with that. You can find more on our main website.'
            : 'This chat covers ' . $topic . ' only.';
    }
}
