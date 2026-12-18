<?php
/**
 * Ordinary settings: the widget switch, the raw-questions toggle and the special
 * instructions. Credentials are NOT here; see SFAF_Chat_Credentials.
 *
 * THE SWITCH IS ON OR OFF, and defaults to off, which is what makes activating the
 * plugin safe. It is a master switch only: it never decides WHERE the widget
 * appears. Placement does that. The widget shows on a page only when someone has
 * put the script tag there by hand; the plugin injects it nowhere, not even here.
 *
 * "Off" is enforced in three places, so no single path leaks past it: the stable
 * script URL serves an empty script, and the ask and starters routes refuse.
 * See is_on() and SFAF_Chat_Widget.
 *
 * BEFORE 1.3.0 there were two "on" values. A stored "public" still reads as on.
 * A stored "admins" reads as OFF: it never let anyone but a logged-in admin on
 * this site use the widget, and turning it into "on for any page with the tag"
 * must be somebody's deliberate choice, not a side effect of an update.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

class SFAF_Chat_Settings {

    const OPTION = 'sfaf_chat_settings';

    const MODE_OFF = 'off';
    const MODE_ON  = 'on';

    /** Stored by 1.2.0 and earlier; read as on. See the note at the top. */
    const LEGACY_PUBLIC = 'public';

    /** What the chat says first, until staff write their own (Welcome & Alerts screen). */
    const DEFAULT_WELCOME = 'Hi! How can I help you today?';
    const MAX_WELCOME     = 300;

    /**
     * WHAT IS SENT PER QUESTION (1.37.4), General screen: default, lowest, highest.
     * Before 1.37.4: 12 pages of up to 500 words, 3 blog excerpts, and the other sites'
     * best 4 pages on every question.
     */
    const RETRIEVAL = array(
        'pages_per_question' => array( 8, 1, 20 ),
        'page_words'         => array( 300, 100, 1000 ),
        'post_excerpts'      => array( 2, 0, 5 ),
    );

    /** A retrieval number, clamped to its range; anything not a number is the default. */
    public static function retrieval( $key ) {
        list( $default, $min, $max ) = self::RETRIEVAL[ $key ];
        $v = self::get( $key );
        return is_numeric( $v ) ? max( $min, min( $max, (int) $v ) ) : $default;
    }

    /** 'relevant' (default: only when the question is about them) or 'always' (before 1.37.4). */
    public static function other_sites() {
        return 'always' === self::get( 'other_sites' ) ? 'always' : 'relevant';
    }

    /** First-run text for the special instructions. Editable, and may be cleared. */
    const SEED_INSTRUCTIONS = 'Never use em dashes; use commas or periods instead';

    public static function defaults() {
        return array(
            'mode'                 => self::MODE_OFF,
            'raw_questions'        => false,
            'special_instructions' => '',
            'welcome'              => '',
            // Gemini thinking level (1.37.3). '' = SFAF_Chat_Models::DEFAULT_THINKING.
            'thinking_level'       => '',
            // How much is sent per question (1.37.4). See retrieval() for the ranges.
            'pages_per_question'   => self::RETRIEVAL['pages_per_question'][0],
            'page_words'           => self::RETRIEVAL['page_words'][0],
            'post_excerpts'        => self::RETRIEVAL['post_excerpts'][0],
            'other_sites'          => 'relevant',
            // 'explicit' (default) or 'implicit': see SFAF_Chat_Prompt_Cache.
            'prompt_cache'         => 'explicit',
        );
    }

    /**
     * Create the option once. add_option() does nothing if it already exists, so
     * this runs safely after every update, and instructions that staff cleared
     * on purpose stay cleared.
     */
    public static function seed() {
        add_option(
            self::OPTION,
            array_merge( self::defaults(), array( 'special_instructions' => self::SEED_INSTRUCTIONS ) )
        );
    }

    public static function all() {
        $stored = get_option( self::OPTION, array() );
        return array_merge( self::defaults(), is_array( $stored ) ? $stored : array() );
    }

    public static function get( $key ) {
        $all = self::all();
        return $all[ $key ] ?? null;
    }

    public static function update( array $changes ) {
        update_option( self::OPTION, array_merge( self::all(), $changes ) );
    }

    /**
     * The welcome message the widget opens with: what staff saved, or the default
     * when nothing is saved. Plain text; the widget renders it with textContent.
     */
    public static function welcome() {
        // Another profile's welcome is its own (1.37.6); the default's is here.
        if ( ! SFAF_Chat_Profiles::is_default() ) {
            return SFAF_Chat_Profiles::welcome();
        }
        $text = trim( (string) self::get( 'welcome' ) );
        return '' !== $text ? $text : self::DEFAULT_WELCOME;
    }

    /** Clean a welcome message on its way in: plain text, line breaks kept, capped. */
    public static function clean_welcome( $text ) {
        $text = sanitize_textarea_field( (string) $text );
        return trim( mb_substr( $text, 0, self::MAX_WELCOME ) );
    }

    /** 'on' or 'off'. Nothing else is ever returned. */
    public static function mode() {
        $mode = self::get( 'mode' );
        return ( self::MODE_ON === $mode || self::LEGACY_PUBLIC === $mode ) ? self::MODE_ON : self::MODE_OFF;
    }

    /** The master switch. Gates the stable script, ask and starters alike. */
    public static function is_on() {
        return self::MODE_ON === self::mode();
    }

    /**
     * Raw question text, for internal testing. The plugin can no longer tell a
     * test page from a page real visitors see, because placement decides that, so
     * this follows the toggle alone. The settings screen says so next to it.
     */
    public static function log_raw_questions() {
        return (bool) self::get( 'raw_questions' ) && self::is_on();
    }
}
