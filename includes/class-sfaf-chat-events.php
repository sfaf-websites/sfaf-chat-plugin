<?php
/**
 * LIVE EVENTS, read straight from the SFAF Calendar plugin on this same site.
 *
 * No feed and no crawl: the calendar's `uc_event` posts are in this database, so
 * they are queried at ask time and are as current as the calendar itself. A
 * cancellation or an unpublish reaches the assistant on the next question.
 *
 * WHAT THE CALENDAR STORES (read from its code, 3.137/3.138):
 *   post type     uc_event, one post per occurrence (a recurring event is many
 *                 posts in one uc_series term)
 *   _uc_event_date  Y-m-d, site timezone. _uc_start_time / _uc_end_time H:i.
 *                 _uc_end_date for a multi-day event.
 *   _uc_cancelled   '1' when cancelled (SFAF_Cancellation::META)
 *   _uc_private     '1' when unlisted (SFAF_Privacy::META)
 *   taxonomies    uc_organizer, uc_series, uc_event_category, uc_venue, and any
 *                 later ones. Read with get_object_taxonomies(), never listed here.
 * Display details (place, cost, contact, description, image) come through the
 * calendar's own sfaf_event_*() helpers, so they read exactly as the event page
 * does. The raw meta fallbacks only run if a helper is missing.
 *
 * DIVISION OF LABOUR. Everything about dates happens here: what is upcoming, what
 * has ended, what is "this weekend", which date is next in a series, and the
 * "Today"/"Tomorrow" label. The model receives a finished list and is told not to
 * compare dates.
 *
 * MATCHING, THEN A SHORT LIST. Keywords first, on stems with the question's synonyms
 * (SFAF_Chat_Core::terms() and SYNONYMS, as pages are ranked, so "Spanish" meets
 * "Programa Latino"), across each event's title, calendar labels, location and
 * description (1.30.0). Every event that matches is kept: title and label matches
 * first, then the rest, soonest first in each. When a message is about events, names a
 * topic, and still nothing matches, the model gets a short, separate list of the
 * next upcoming events in the window (titles and calendar labels only) as
 * CANDIDATES, and decides itself whether one is clearly what was asked. Keyword
 * overlap can't see that connection; the model can. The candidates are marked as
 * unmatched, and the prompt holds it to offering one only when it clearly fits.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

class SFAF_Chat_Events {

    const POST_TYPE = 'uc_event';

    // The record id for the calendar page. Never change it once live.
    const CALENDAR_ID = 'events-calendar';

    // The upcoming list, cached (1.37.3). Cleared on any event change: see register().
    const CACHE_KEY     = 'sfaf_chat_events_upcoming';
    const CACHE_SECONDS = 300;

    const MAX_SCAN     = 300;   // upcoming occurrences considered per question, soonest first
    // Matched events handed to the model, one per series (1.30.0, was 6). Ten full
    // records is about the size of RELATED PAGES, and more than a phone-sized list a
    // visitor will read; past it the model is told how many there are and points to
    // the calendar.
    const MAX_SENT     = 10;
    const GENERAL_SENT = 5;     // "what's coming up?" with no topic
    const ALSO_ON      = 3;     // later dates of a series, listed on its next one
    const DESC_WORDS   = 120;
    const CANDIDATES   = 20;    // unmatched short list: series, next date each
    const WINDOW_SENT  = 12;    // matched events in a window: each date listed, soonest first

    // Words that make a message about events. Compared after SFAF_Chat_Core::tokenize(),
    // which folds a trailing s, so both spellings are listed where that matters.
    const EVENT_WORDS = array(
        'event', 'calendar', 'happening', 'upcoming', 'workshop', 'meetup', 'gathering',
        'class', 'classe', 'session', 'meeting', 'activity', 'activitie', 'going', 'scheduled',
        'evento', 'calendario', 'taller', 'tallere', 'actividad', 'actividade', 'reunion', 'reunión',
    );

    // Time words, which choose a window and are never a topic.
    const TIME_WORDS = array(
        'today', 'tonight', 'tomorrow', 'week', 'weekend', 'month', 'next', 'soon', 'coming',
        'later', 'now', 'date', 'time', 'schedule', 'hoy', 'mañana', 'manana', 'semana', 'fin',
        'mes', 'próximo', 'proximo', 'próxima', 'proxima', 'pronto', 'noche',
    );

    // Words too common in event and program names to identify one by themselves.
    // "health" is the reason: "health events" must not mean "Black Health".
    const GENERIC_WORDS = array(
        'health', 'service', 'program', 'programa', 'community', 'group', 'support', 'night',
        'day', 'free', 'center', 'centre', 'online', 'person', 'virtual', 'monthly', 'weekly',
        'series', 'new', 'open', 'social', 'any', 'there', 'other', 'salud', 'grupo', 'servicio',
        'where', 'start', 'much', 'cost', 'register', 'sign',
    );

    /** Is the calendar on this site? */
    public static function available() {
        return post_type_exists( self::POST_TYPE );
    }

    /**
     * What to show the model for this question.
     *
     * @param string   $question   The live message.
     * @param string[] $user_turns Earlier visitor messages, oldest first.
     * @return array{events:array,calendar:array|null,note:string}
     *   events    records of type "event", ready for the record map
     *   calendar  the calendar page record, or null when events are irrelevant
     *   candidates  short records (title, date, labels), sent only when the message
     *               is about events, names a topic, and nothing matched. The model
     *               picks from these, or none.
     *   note      one line for the model saying how the list was chosen
     *   organizers  organizer names of the matched events, most relevant first, so
     *               the endpoint can find the program's own page
     *   topics      the calendar labels the question matched ("World AIDS Day"), so
     *               the endpoint can find a page about the topic as a whole (1.32.0)
     */
    public static function for_question( $question, array $user_turns = array() ) {
        $none = array( 'events' => array(), 'candidates' => array(), 'calendar' => null, 'note' => '', 'organizers' => array(), 'eventish' => false );
        if ( ! self::available() ) {
            return $none;
        }
        $out = self::find( $question, $user_turns );
        // Whether the message asks about events in its own words (1.37.0), so the
        // endpoint can hold the reply to what was shown: never a list intro with
        // nothing under it. A follow-up that names no event word ("what time does it
        // start?") is not.
        $out['eventish'] = isset( $out['eventish'] )
            ? (bool) $out['eventish']
            : self::is_eventish( SFAF_Chat_Core::tokenize( $question ) );
        return $out;
    }

    private static function find( $question, array $user_turns ) {
        $none = array( 'events' => array(), 'candidates' => array(), 'calendar' => null, 'note' => '', 'organizers' => array(), 'eventish' => false );

        $tokens   = array_values( array_unique( SFAF_Chat_Core::tokenize( $question ) ) );
        $eventish = self::is_eventish( $tokens );
        $window   = self::window( $tokens, $question );
        if ( null !== $window && ! empty( $window['used'] ) ) {
            // A named date's words ("Friday", "December", "12") are never a topic.
            $tokens = array_values( array_diff( $tokens, $window['used'] ) );
        }

        $all = self::upcoming();
        if ( array() === $all ) {
            return $eventish
                ? array( 'events' => array(), 'candidates' => array(), 'calendar' => self::calendar_record(), 'note' => 'There are no upcoming events on the calendar right now. Say so plainly, and point to the events calendar.', 'eventish' => true )
                : $none;
        }

        /*
         * A PLACE (1.37.0): "events at Strut", "anything online", "at the 6th Street
         * Center". Only on a message about events. The place's own words leave the
         * topic, and only events held there are considered. Most live events carry no
         * venue label, so the place is read from the location text, the labels and the
         * title, by address as well as by name ("470 Castro" is Strut).
         */
        $place = $eventish ? self::place( $question ) : null;
        $scan  = $all;   // what the calendar returned, for "did the scan cover the window?"
        if ( null !== $place ) {
            $tokens = array_values( array_diff( $tokens, self::PLACES[ $place ]['words'] ) );
            $all    = array_values( array_filter( $all, function ( $e ) use ( $place ) {
                return self::at_place( $e, $place );
            } ) );
            $where_label = self::PLACES[ $place ]['label'];
            if ( array() === $all ) {
                return array(
                    'events'     => array(),
                    'candidates' => array(),
                    'calendar'   => self::calendar_record(),
                    'note'       => 'There are no upcoming events ' . $where_label . ' on the calendar' . ( null !== $window ? ' for ' . $window['label'] : '' ) . '. Say so plainly, and point to the events calendar.',
                    'eventish'   => true,
                );
            }
            if ( null !== $window ) {
                $in = array_values( array_filter( $all, function ( $e ) use ( $window ) {
                    return $e['date'] >= $window['from'] && $e['date'] <= $window['to'];
                } ) );
                if ( array() === $in ) {
                    return array(
                        'events'     => array(),
                        'candidates' => array(),
                        'calendar'   => self::calendar_record(),
                        'note'       => 'There are no events ' . $where_label . ' on the calendar for ' . $window['label'] . '. Say so plainly, and point to the events calendar for other dates.',
                        'eventish'   => true,
                    );
                }
            }
        }

        $match = self::match( $all, $tokens );

        // A follow-up ("what time does it start?") names nothing; the subject is
        // earlier in the thread. Only when this message is about events, or names no
        // subject of its own (1.30.0; was "two words or fewer"), so an unrelated new
        // question stays unrelated: with stems, "How do I donate?" after "Where can I
        // get tested?" would otherwise pull in the calendar's testing events.
        if ( array() === $match['events'] && ( $eventish || array() === self::meaningful( $tokens ) ) ) {
            $prior = array();
            foreach ( array_slice( $user_turns, -2 ) as $t ) {
                $prior = array_merge( $prior, SFAF_Chat_Core::tokenize( $t ) );
            }
            $prior = array_values( array_unique( $prior ) );
            if ( array() !== $prior ) {
                $match = self::match( $all, $prior );
                if ( array() !== $match['events'] ) {
                    $eventish = true;
                    if ( null === $window ) {
                        $window = self::window( $prior );
                    }
                }
            }
        }

        $general = false;
        if ( array() === $match['events'] ) {
            // A topic was named and nothing on the calendar is clearly it: do not
            // guess. Send the calendar page only.
            if ( ! $eventish ) {
                return $none;
            }
            if ( array() !== self::content_tokens( $tokens ) ) {
                return self::candidates( $all, $window );
            }
            // "What's coming up?" with no topic: the next events, in order.
            $general = true;
            $match   = array( 'events' => $all, 'why' => '' );
        }

        $picked = $match['events'];

        /*
         * A topic matched and no window was named (1.30.0): every matching upcoming
         * event, one record per series at its next date with the dates after it, up to
         * MAX_SENT. Before 1.30.0 this listed every date of the next two weeks, which
         * spent the list on one weekly series and left other matches out.
         */
        if ( ! $general && null === $window ) {
            $records = self::to_records( $picked, self::MAX_SENT, $all );
            $total   = self::distinct( $picked );
            return array(
                'events'     => $records,
                'candidates' => array(),
                'calendar'   => self::calendar_record(),
                'note'       => 'Matched to the question by ' . $match['why'] . '. '
                    . ( $total > count( $records )
                        ? 'There are ' . $total . ' matching upcoming events and only the first ' . count( $records ) . ' are listed: list these, then say there are more and point to the events calendar for the rest. '
                        : 'These are ALL the matching upcoming events. ' )
                    . 'A repeating event is listed once, at its next date, with the dates after it. ' . self::ORDER_NOTE
                    . ( null !== $place ? ' Only events ' . self::PLACES[ $place ]['label'] . ' are listed.' : '' ),
                'organizers' => self::organizers( $picked, $match ),
                'topics'     => (array) ( $match['hit_names'] ?? array() ),
            );
        }

        $window_note = '';
        if ( null !== $window ) {
            $picked = array_values( array_filter( $picked, function ( $e ) use ( $window ) {
                return $e['date'] >= $window['from'] && $e['date'] <= $window['to'];
            } ) );
            $window_note = ' The visitor asked about ' . $window['label'] . ', so only events in that window are listed.';
            if ( array() === $picked ) {
                $last    = end( $scan );
                $covered = count( $scan ) < self::MAX_SCAN || $last['date'] >= $window['to'];
                return array(
                    'events'     => array(),
                    'candidates' => array(),
                    'calendar'   => self::calendar_record(),
                    'note'       => $covered
                        ? 'There are no ' . ( $general ? '' : 'matching ' ) . 'events on the calendar for ' . $window['label'] . '. Say so, and point to the events calendar for other dates.'
                        : 'Point the visitor to the events calendar for ' . $window['label'] . '. Do not name or guess an event, date or time.',
                );
            }
        }

        // A window or a place names what to list, so each date in it is listed
        // (1.37.0: "what's on tomorrow?" listed one per series before).
        $records = null !== $window
            ? self::to_occurrences( $picked, self::WINDOW_SENT )
            : self::to_records( $picked, ( $general && null === $place ) ? self::GENERAL_SENT : self::MAX_SENT, $all );
        $more = null !== $window ? count( $picked ) > count( $records ) : self::distinct( $picked ) > count( $records );

        $place_note = null !== $place ? ' Only events ' . self::PLACES[ $place ]['label'] . ' are listed.' : '';
        $note = $general
            ? 'Not matched to a topic: these are simply the next events on the calendar' . ( null !== $window ? ' for ' . $window['label'] : '' ) . '. Show them all.'
                . ( $more && ( null !== $window || null !== $place )
                    ? ' There are more than these: say so and point to the events calendar for the rest.'
                    : '' )
            : 'Matched to the question by ' . $match['why'] . '. ' . self::ORDER_NOTE
                . ( count( $picked ) > self::WINDOW_SENT
                    ? ' There are ' . count( $picked ) . ' matching dates and only the first ' . self::WINDOW_SENT . ' are listed: list these, then say there are more and point to the events calendar for the rest.'
                    : '' );

        return array(
            'events'     => $records,
            'candidates' => array(),
            'calendar'   => self::calendar_record(),
            'note'       => $note . $window_note . $place_note,
            'organizers' => $general
                ? ( null !== $place && isset( self::PLACES[ $place ]['program'] )
                    ? array_values( array_unique( array_merge( array( self::PLACES[ $place ]['program'] ), self::organizers( $picked, array() ) ) ) )
                    : array() )
                : self::organizers( $picked, $match ),
            'topics'     => $general ? array() : (array) ( $match['hit_names'] ?? array() ),
        );
    }

    // How a matched list is ordered, for the model (1.30.0).
    const ORDER_NOTE = 'Order: events whose title or calendar label matched come first, then events that only mention it in their description or location; within each, the closest matches first, then the soonest. List every one, in this order.';

    /**
     * Which dates are one repeating event: the same series AND the same title
     * (1.30.0), or '' for an event on its own. The series alone is not enough: the
     * live calendar files different events under one series ("World AIDS Day" holds
     * the breakfast, the vigil and the performance), and those are separate events.
     */
    private static function repeat_key( array $e ) {
        return $e['series'] ? $e['series'] . '|' . mb_strtolower( trim( (string) $e['title'] ) ) : '';
    }

    /** How many different events: a repeating event counts once. */
    private static function distinct( array $events ) {
        $keys = array();
        foreach ( $events as $e ) {
            $k = self::repeat_key( $e );
            $keys[ '' !== $k ? 's' . $k : 'e' . $e['id'] ] = true;
        }
        return count( $keys );
    }

    /**
     * Organizer names of these events, most relevant first: organizers the question
     * named come first, then by how many of the events each runs. Used only to find
     * the program's own page; never shown as a claim.
     */
    private static function organizers( array $events, array $match ) {
        $count = array();
        foreach ( $events as $e ) {
            foreach ( (array) ( $e['terms']['uc_organizer'] ?? array() ) as $name ) {
                $count[ $name ] = ( $count[ $name ] ?? 0 ) + 1;
            }
        }
        arsort( $count );
        $named = array_values( array_intersect( array_keys( $count ), (array) ( $match['hit_names'] ?? array() ) ) );
        return array_values( array_unique( array_merge( $named, array_keys( $count ) ) ) );
    }

    /**
     * Every date of these events, soonest first, capped at $limit. The first date of
     * a series is a full record; its later dates are short (title, date, labels),
     * because the model already has the details once.
     */
    private static function to_occurrences( array $events, $limit ) {
        $seen = array();
        $out  = array();
        foreach ( $events as $e ) {
            $key    = self::repeat_key( $e );
            $repeat = '' !== $key && isset( $seen[ $key ] );
            $rec    = self::record( $e, array(), $repeat );
            if ( null !== $rec ) {
                $out[] = $rec;
                if ( '' !== $key ) {
                    $seen[ $key ] = true;
                }
            }
            if ( count( $out ) >= $limit ) {
                break;
            }
        }
        return $out;
    }

    /**
     * Nothing matched the topic the visitor named: the next upcoming events in the
     * window, one per series, as short candidates for the model to judge. When the
     * window holds nothing, the server says so, as before.
     */
    private static function candidates( array $all, $window ) {
        $pool = $all;
        $when = '';
        if ( null !== $window ) {
            $pool = array_values( array_filter( $all, function ( $e ) use ( $window ) {
                return $e['date'] >= $window['from'] && $e['date'] <= $window['to'];
            } ) );
            $when = ' ' . $window['label'];
        }

        $records = array() === $pool ? array() : self::to_records( $pool, self::CANDIDATES, $all, true );
        if ( array() === $records ) {
            $last    = end( $all );
            $covered = null === $window || count( $all ) < self::MAX_SCAN || $last['date'] >= $window['to'];
            return array(
                'events'     => array(),
                'candidates' => array(),
                'calendar'   => self::calendar_record(),
                'note'       => $covered && null !== $window
                    ? 'There are no events on the calendar for ' . $window['label'] . '. Say so, and point to the events calendar for other dates.'
                    : 'No upcoming event clearly matches what the visitor asked about. Do not name or guess an event, date or time. Point them to the events calendar.',
            );
        }

        return array(
            'events'     => array(),
            'candidates' => $records,
            'calendar'   => self::calendar_record(),
            'note'       => 'No event matched the visitor\'s words, so OTHER UPCOMING EVENTS lists the next events' . $when . ' for you to judge.',
        );
    }

    /* ============================== THE QUERY ============================= */

    /**
     * Every upcoming, listed occurrence, soonest first, as light arrays for matching.
     *
     * publish only (so not drafts, pending or scheduled), no password, not private,
     * not cancelled (whether the organizer kept it listed or not), dated today or
     * later, and not already over today.
     *
     * @return array[] id, date, start, title, text, series (term id), terms
     *                 (taxonomy => names), tax_labels
     */
    public static function upcoming() {
        // Cached for CACHE_SECONDS (1.37.3), and only for the day it was read on, so
        // midnight never serves yesterday's list. Any change to an event clears it
        // (register()), so an edit shows on the next question.
        // Also only for the taxonomies registered now, since a new one adds labels.
        $day    = wp_date( 'Y-m-d', null, wp_timezone() );
        $taxes  = md5( wp_json_encode( self::taxonomies() ) );
        $cached = get_transient( self::CACHE_KEY );
        if ( is_array( $cached ) && ( $cached['day'] ?? '' ) === $day && ( $cached['taxes'] ?? '' ) === $taxes && is_array( $cached['events'] ?? null ) ) {
            self::$from_cache = true;
            return $cached['events'];
        }
        self::$from_cache = false;
        $events = self::query_upcoming();
        set_transient( self::CACHE_KEY, array( 'day' => $day, 'taxes' => $taxes, 'events' => $events ), self::CACHE_SECONDS );
        return $events;
    }

    /** Whether the last upcoming() came from the cache. For tests. */
    public static $from_cache = false;

    /**
     * Clear the cache whenever an event changes (1.37.3): saved, published, trashed,
     * restored or deleted, a field of it changed (cancelled, private, date, time), or
     * its labels. A change to a label itself (renaming an organizer) clears it too.
     */
    public static function register() {
        add_action( 'save_post_' . self::POST_TYPE, array( __CLASS__, 'flush_cache' ) );
        foreach ( array( 'trashed_post', 'untrashed_post', 'deleted_post', 'clean_post_cache' ) as $hook ) {
            add_action( $hook, array( __CLASS__, 'flush_if_event' ) );
        }
        foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $hook ) {
            add_action( $hook, function ( $meta_id, $post_id ) {
                self::flush_if_event( $post_id );
            }, 10, 2 );
        }
        add_action( 'set_object_terms', function ( $post_id ) {
            self::flush_if_event( $post_id );
        } );
        foreach ( array( 'edited_term', 'delete_term' ) as $hook ) {
            add_action( $hook, function ( $term_id, $tt_id, $taxonomy ) {
                if ( in_array( $taxonomy, get_object_taxonomies( self::POST_TYPE ), true ) ) {
                    self::flush_cache();
                }
            }, 10, 3 );
        }
    }

    public static function flush_if_event( $post_id ) {
        if ( self::POST_TYPE === get_post_type( (int) $post_id ) ) {
            self::flush_cache();
        }
    }

    public static function flush_cache() {
        delete_transient( self::CACHE_KEY );
    }

    /** The query itself, uncached. */
    private static function query_upcoming() {
        $cancel_key  = class_exists( 'SFAF_Cancellation' ) ? SFAF_Cancellation::META : '_uc_cancelled';
        $private_key = class_exists( 'SFAF_Privacy' ) ? SFAF_Privacy::META : '_uc_private';

        // The calendar stores dates in the site timezone, so "today" is taken there,
        // exactly as its own listings do.
        $today = wp_date( 'Y-m-d', null, wp_timezone() );

        $absent_or_not = function ( $key ) {
            return array(
                'relation' => 'OR',
                array( 'key' => $key, 'compare' => 'NOT EXISTS' ),
                array( 'key' => $key, 'value' => array( '', '0' ), 'compare' => 'IN' ),
            );
        };

        // Same shape as the calendar's own builder: meta_key for the order, the
        // date window and the two exclusions as siblings under AND.
        $q = new WP_Query( array(
            'post_type'           => self::POST_TYPE,
            'post_status'         => 'publish',
            'has_password'        => false,
            'posts_per_page'      => self::MAX_SCAN,
            'no_found_rows'       => true,
            'ignore_sticky_posts' => true,
            'meta_key'            => '_uc_event_date',
            'orderby'             => 'meta_value',
            'order'               => 'ASC',
            'meta_query'          => array(
                'relation' => 'AND',
                array( 'key' => '_uc_event_date', 'value' => $today, 'compare' => '>=', 'type' => 'DATE' ),
                $absent_or_not( $private_key ),
                $absent_or_not( $cancel_key ),
            ),
        ) );

        $taxonomies = self::taxonomies();
        $out        = array();

        foreach ( $q->posts as $post ) {
            $id = (int) $post->ID;

            // Asked again through the calendar's own answers, in case the query
            // missed a shape of stored value it doesn't know about.
            if ( self::is_cancelled( $id ) || self::is_private( $id ) || self::has_ended( $id ) ) {
                continue;
            }
            $date = (string) get_post_meta( $id, '_uc_event_date', true );
            if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
                continue;
            }

            $terms  = array();
            $series = 0;
            foreach ( $taxonomies as $tax => $label ) {
                $got = get_the_terms( $id, $tax );
                if ( ! $got || is_wp_error( $got ) ) {
                    continue;
                }
                foreach ( $got as $t ) {
                    $terms[ $tax ][ (int) $t->term_id ] = self::plain( $t->name );
                }
                if ( 'uc_series' === $tax ) {
                    $series = (int) reset( $got )->term_id;
                }
            }

            $out[] = array(
                'id'     => $id,
                'date'   => $date,
                'start'  => (string) get_post_meta( $id, '_uc_start_time', true ),
                'title'  => self::plain( get_the_title( $id ) ),
                'text'   => self::description( $id ),
                'where'  => self::location( $id ),   // matched too (1.30.0)
                'online' => self::is_online( $id ),  // for "online events" (1.37.0)
                'series' => $series,
                'terms'  => $terms,
            );
        }

        // The query orders by date only; within a day, by start time.
        usort( $out, function ( $a, $b ) {
            return array( $a['date'], $a['start'] ?: '99' ) <=> array( $b['date'], $b['start'] ?: '99' );
        } );
        return $out;
    }

    /**
     * The public taxonomies on events, read now, so a new one is picked up as soon
     * as the calendar registers it. taxonomy => singular label.
     */
    public static function taxonomies() {
        $out = array();
        foreach ( get_object_taxonomies( self::POST_TYPE, 'objects' ) as $tax ) {
            if ( empty( $tax->public ) ) {
                continue;
            }
            $label = isset( $tax->labels->singular_name ) ? (string) $tax->labels->singular_name : (string) $tax->label;
            $out[ $tax->name ] = self::plain( $label );
        }
        return $out;
    }

    /* ============================== MATCHING ============================== */

    /**
     * Which upcoming events the tokens are about (1.30.0).
     *
     * Every question word that could identify something (not an event, time or
     * generic word) is a group: its stem, and the stems of its synonyms. An event is
     * looked at in four places, each on stems (SFAF_Chat_Core::terms()): its title,
     * its calendar labels (every taxonomy), its location and its description.
     *
     * An event matches when
     *   - one of its calendar labels matches: every meaningful word of the label is in
     *     the question, or the question has a word that belongs to that label alone
     *     among all live labels ("aging" for Aging Services). The labels come from
     *     the events themselves, so one with nothing upcoming is never offered; or
     *   - the four places together hold enough of the question: two of its groups, or
     *     its only one. So one incidental word in a long question is not a match.
     *
     * Every match is kept. A title or label match comes first, then the events that
     * only mention it in the description or location; within each, the events that
     * hold more of the question's words first, then the soonest.
     * Before 1.30.0 a label match returned label matches only, and the rest kept only
     * the top band of scores, so an event that said "World AIDS Day" in its
     * description was dropped when another said it in its title.
     *
     * @return array{events:array,why:string,hit_names:array}
     */
    private static function match( array $all, array $tokens ) {
        $none  = array( 'events' => array(), 'why' => '', 'hit_names' => array() );
        $words = array_values( array_unique( self::meaningful( $tokens ) ) );
        if ( array() === $words ) {
            return $none;
        }

        // One group per word: its stem and its synonyms' stems.
        $syns    = SFAF_Chat_Core::synonyms_of( $words );
        $groups  = array();
        $content = array();   // every stem of every group
        foreach ( $words as $w ) {
            $g = array( SFAF_Chat_Core::stem( $w ) => true );
            foreach ( self::meaningful( $syns[ $w ] ?? array() ) as $s ) {
                $g[ SFAF_Chat_Core::stem( $s ) ] = true;
            }
            $groups[] = $g;
            $content += $g;
        }
        $need = min( 2, count( $groups ) );

        /* ---- calendar labels ---- */
        $names = array();   // "tax|term_id" => name
        foreach ( $all as $e ) {
            foreach ( $e['terms'] as $tax => $list ) {
                foreach ( $list as $tid => $name ) {
                    $names[ $tax . '|' . $tid ] = $name;
                }
            }
        }
        $label_stems = function ( $name ) {
            return array_values( array_unique( array_map( array( 'SFAF_Chat_Core', 'stem' ), self::meaningful( SFAF_Chat_Core::tokenize( $name ) ) ) ) );
        };
        $df = array();   // stem => how many distinct label names use it
        foreach ( array_unique( $names ) as $name ) {
            foreach ( $label_stems( $name ) as $w ) {
                $df[ $w ] = ( $df[ $w ] ?? 0 ) + 1;
            }
        }
        $hit_terms = array();
        foreach ( $names as $key => $name ) {
            $stems = $label_stems( $name );
            if ( array() === $stems ) {
                continue;
            }
            $all_in      = array() === array_diff( $stems, array_keys( $content ) );
            $distinctive = false;
            foreach ( $stems as $w ) {
                if ( isset( $content[ $w ] ) && 1 === ( $df[ $w ] ?? 0 ) && mb_strlen( $w ) >= 4 ) {
                    $distinctive = true;
                    break;
                }
            }
            if ( $all_in || $distinctive ) {
                $hit_terms[ $key ] = true;
            }
        }

        /* ---- each event ---- */
        $hits = array();   // [tier, words covered, position, event]
        $by   = array();   // which places matched, for the note
        foreach ( $all as $pos => $e ) {
            $label_hit = false;
            $label_txt = array();
            foreach ( $e['terms'] as $tax => $list ) {
                foreach ( $list as $tid => $name ) {
                    $label_txt[] = $name;
                    if ( isset( $hit_terms[ $tax . '|' . $tid ] ) ) {
                        $label_hit = true;
                    }
                }
            }
            $places = array(
                'event title'    => array_flip( SFAF_Chat_Core::terms( $e['title'] ) ),
                'calendar label' => array_flip( SFAF_Chat_Core::terms( implode( ' ', $label_txt ) ) ),
                'location'       => array_flip( SFAF_Chat_Core::terms( (string) ( $e['where'] ?? '' ) ) ),
                'description'    => array_flip( SFAF_Chat_Core::terms( $e['text'] ) ),
            );
            $covered  = 0;
            $in_title = false;
            $where    = array();
            foreach ( $groups as $g ) {
                foreach ( $places as $place => $stems ) {
                    if ( array() !== array_intersect_key( $g, $stems ) ) {
                        $covered++;
                        $where[ $place ] = true;
                        $in_title        = $in_title || 'event title' === $place;
                        break;
                    }
                }
            }
            if ( ! $label_hit && $covered < $need ) {
                continue;
            }
            // Tier 0: the title or a calendar label matched. Tier 1: only the
            // description or the location.
            $hits[] = array( ( $label_hit || $in_title ) ? 0 : 1, $covered, $pos, $e );
            $by    += $where;
        }
        if ( array() === $hits ) {
            return $none;
        }
        // Within a tier, the events holding more of the question first, then soonest
        // ($all is soonest first, so its position is the date order).
        usort( $hits, function ( $a, $b ) {
            return array( $a[0], -$a[1], $a[2] ) <=> array( $b[0], -$b[1], $b[2] );
        } );

        $hit_names = array_values( array_unique( array_intersect_key( $names, $hit_terms ) ) );
        $why       = array();
        if ( array() !== $hit_names ) {
            $why[] = 'calendar label "' . implode( '", "', $hit_names ) . '"';
            unset( $by['calendar label'] );
        }
        foreach ( array( 'event title', 'calendar label', 'location', 'description' ) as $place ) {
            if ( isset( $by[ $place ] ) ) {
                $why[] = $place;
            }
        }
        return array(
            'events'    => array_column( $hits, 3 ),
            'why'       => implode( ', ', $why ),
            'hit_names' => $hit_names,
        );
    }

    private static function is_eventish( array $tokens ) {
        return array() !== array_intersect( $tokens, self::EVENT_WORDS );
    }

    /** Tokens that name a subject: not event words, not time words. */
    private static function content_tokens( array $tokens ) {
        return array_values( array_diff( $tokens, self::EVENT_WORDS, self::TIME_WORDS ) );
    }

    /** Words in a term name that could identify it. */
    private static function meaningful( array $tokens ) {
        return array_values( array_diff( $tokens, self::EVENT_WORDS, self::TIME_WORDS, self::GENERIC_WORDS ) );
    }

    /**
     * A date window named in the question, worked out here so the model never has
     * to: today, tonight, tomorrow, this week, the weekend, next week, this month,
     * next month. English and Spanish. null when none is named.
     *
     * @return array{from:string,to:string,label:string}|null
     */
    private static function window( array $tokens, $question = '' ) {
        $has = array_flip( $tokens );
        $tz  = wp_timezone();
        $now = new DateTimeImmutable( 'now', $tz );
        $d   = function ( DateTimeImmutable $x ) {
            return $x->format( 'Y-m-d' );
        };
        $span = function ( DateTimeImmutable $from, DateTimeImmutable $to, $label, array $used = array() ) use ( $d ) {
            return array( 'from' => $d( $from ), 'to' => $d( $to ), 'label' => $label, 'used' => $used );
        };
        $next = isset( $has['next'] ) || isset( $has['próxima'] ) || isset( $has['proxima'] ) || isset( $has['próximo'] ) || isset( $has['proximo'] );

        // A named date (1.37.0): "December 12", "Dec. 12th", "12 de diciembre", "12/12".
        $named = self::named_date( (string) $question, $now );
        if ( null !== $named ) {
            return $span( $named['date'], $named['date'], $named['date']->format( 'l, F j' ), $named['used'] );
        }

        if ( isset( $has['today'] ) || isset( $has['tonight'] ) || isset( $has['hoy'] ) ) {
            return $span( $now, $now, 'today' );
        }
        // "mañana" is tomorrow, unless it is "la mañana" / "por la mañana" (the morning).
        if ( isset( $has['tomorrow'] ) || ( ( isset( $has['mañana'] ) || isset( $has['manana'] ) )
            && ! preg_match( '/\b(la|esta|cada)\s+ma[nñ]ana\b/iu', (string) $question ) ) ) {
            $t = $now->modify( '+1 day' );
            return $span( $t, $t, 'tomorrow' );
        }
        if ( isset( $has['weekend'] ) || ( isset( $has['fin'] ) && isset( $has['semana'] ) ) ) {
            $dow = (int) $now->format( 'N' );   // 1 Mon .. 7 Sun
            $sat = $dow >= 6 ? $now : $now->modify( 'next saturday' );
            $sun = 7 === $dow ? $now : $sat->modify( '+1 day' );
            // "Next weekend" is ambiguous on a weekday; the coming one is taken.
            return $span( $sat, $sun, 'the weekend' );
        }
        if ( isset( $has['week'] ) || isset( $has['semana'] ) ) {
            $dow    = (int) $now->format( 'N' );
            $sunday = 7 === $dow ? $now : $now->modify( 'next sunday' );
            if ( $next ) {
                return $span( $sunday->modify( '+1 day' ), $sunday->modify( '+7 days' ), 'next week' );
            }
            return $span( $now, $sunday, 'this week' );
        }
        if ( isset( $has['month'] ) || isset( $has['mes'] ) ) {
            if ( $next ) {
                $first = $now->modify( 'first day of next month' );
                return $span( $first, $first->modify( 'last day of this month' ), 'next month' );
            }
            return $span( $now, $now->modify( 'last day of this month' ), 'this month' );
        }
        // A day of the week (1.37.0): "on Friday", "this Saturday", "el viernes". The
        // coming one, today included; "next Friday" is ambiguous and taken the same way.
        foreach ( self::WEEKDAYS as $n => $names ) {
            foreach ( $names as $w ) {
                if ( isset( $has[ $w ] ) ) {
                    $dow = (int) $now->format( 'N' );
                    $day = $dow === $n ? $now : $now->modify( 'next ' . self::WEEKDAYS[ $n ][0] );
                    return $span( $day, $day, $day->format( 'l, F j' ), $names );
                }
            }
        }
        return null;
    }

    // Day names as tokenize() leaves them (it folds a trailing s on longer words, so
    // "lunes" arrives as "lune"), 1 = Monday. The English name is first.
    const WEEKDAYS = array(
        1 => array( 'monday', 'lunes', 'lune' ),
        2 => array( 'tuesday', 'martes', 'marte' ),
        3 => array( 'wednesday', 'miércoles', 'miércole', 'miercoles', 'miercole' ),
        4 => array( 'thursday', 'jueves', 'jueve' ),
        5 => array( 'friday', 'viernes', 'vierne' ),
        6 => array( 'saturday', 'sábado', 'sabado' ),
        7 => array( 'sunday', 'domingo' ),
    );

    const MONTHS = array(
        1 => array( 'january', 'jan', 'enero' ), 2 => array( 'february', 'feb', 'febrero' ),
        3 => array( 'march', 'mar', 'marzo' ), 4 => array( 'april', 'apr', 'abril' ),
        5 => array( 'may', 'mayo' ), 6 => array( 'june', 'jun', 'junio' ),
        7 => array( 'july', 'jul', 'julio' ), 8 => array( 'august', 'aug', 'agosto' ),
        9 => array( 'september', 'sept', 'sep', 'septiembre', 'setiembre' ), 10 => array( 'october', 'oct', 'octubre' ),
        11 => array( 'november', 'nov', 'noviembre' ), 12 => array( 'december', 'dec', 'diciembre' ),
    );

    /**
     * A calendar date named in the message (1.37.0), the next one on or after today:
     * "December 12", "Dec 12th", "the 12th of December", "12 de diciembre", "12/12".
     * Returns the date and the tokens that named it, or null.
     *
     * @return array{date:DateTimeImmutable,used:string[]}|null
     */
    private static function named_date( $question, DateTimeImmutable $now ) {
        $q = mb_strtolower( (string) $question );
        $month_of = array();
        foreach ( self::MONTHS as $n => $names ) {
            foreach ( $names as $w ) {
                $month_of[ $w ] = $n;
            }
        }
        $alt   = implode( '|', array_map( function ( $w ) {
            return preg_quote( $w, '/' );
        }, array_keys( $month_of ) ) );
        $month = null;
        $day   = null;
        if ( preg_match( '/\b(' . $alt . ')\.?\s+(\d{1,2})(?:st|nd|rd|th)?\b/u', $q, $m ) ) {
            $month = $month_of[ $m[1] ];
            $day   = (int) $m[2];
        } elseif ( preg_match( '/\b(\d{1,2})(?:st|nd|rd|th)?\s+(?:of\s+|de\s+)?(' . $alt . ')\b/u', $q, $m ) ) {
            $month = $month_of[ $m[2] ];
            $day   = (int) $m[1];
        } elseif ( preg_match( '#\b(\d{1,2})/(\d{1,2})(?:/\d{2,4})?\b#', $q, $m ) ) {
            $month = (int) $m[1];
            $day   = (int) $m[2];
        }
        if ( null === $month || $day < 1 || $day > 31 || $month < 1 || $month > 12 ) {
            return null;
        }
        $year = (int) $now->format( 'Y' );
        foreach ( array( $year, $year + 1 ) as $y ) {
            if ( ! checkdate( $month, $day, $y ) ) {
                continue;
            }
            $date = $now->setDate( $y, $month, $day );
            if ( $date->format( 'Y-m-d' ) >= $now->format( 'Y-m-d' ) ) {
                $used = array_merge( self::MONTHS[ $month ], array( (string) $day, sprintf( '%02d', $day ), $day . 'st', $day . 'nd', $day . 'rd', $day . 'th', (string) $month ) );
                return array( 'date' => $date, 'used' => $used );
            }
        }
        return null;
    }

    /*
     * PLACES (1.37.0). Where an event is held, as a visitor names it. "ask" finds it in
     * the message; "at" finds it in an event's location text, labels and title, by
     * name or by address, since most live events carry no venue label. "words" are
     * the tokens that leave the topic once the place is found. Online is the
     * calendar's own flag (online or hybrid), never a word in the description.
     */
    const PLACES = array(
        'strut'       => array(
            'label' => 'at Strut',
            'ask'   => '/\bstrut\b/iu',
            'at'    => '/\bstrut\b|\b470\s+castro\b/iu',
            'words' => array( 'strut' ),
            // Also a program: its page is the PROGRAM PAGE for a list of events there.
            'program' => 'Strut',
        ),
        'sixth'       => array(
            'label' => 'at the 6th Street Center',
            'ask'   => '/\b(?:6th|sixth)\s+(?:street|st\b)|\b117\s+6th\b|\bcalle\s+6\b/iu',
            'at'    => '/\b(?:6th|sixth)\s+(?:street|st\b)|\b117\s+6th\b/iu',
            'words' => array( '6th', 'sixth', 'street', 'center', 'centre', '117', 'calle' ),
        ),
        'main-office' => array(
            'label' => 'at our Main Office',
            'ask'   => '/\bmain\s+office\b|\b940\s+howard\b|\bheadquarters\b|\boficina\s+principal\b/iu',
            'at'    => '/\bmain\s+office\b|\b940\s+howard\b/iu',
            'words' => array( 'main', 'office', '940', 'howard', 'headquarter', 'oficina', 'principal' ),
        ),
        'online'      => array(
            'label' => 'online',
            'ask'   => '/\b(?:online|virtual(?:ly)?|zoom|remote(?:ly)?|en\s+l[ií]nea|virtuales)\b/iu',
            'at'    => null,
            'words' => array( 'online', 'virtual', 'virtually', 'zoom', 'remote', 'remotely', 'línea', 'linea', 'virtuale' ),
        ),
    );

    /** The place the message names, or null. Strut is checked last: "Strut" is also a program. */
    private static function place( $question ) {
        foreach ( array( 'sixth', 'main-office', 'online', 'strut' ) as $key ) {
            if ( preg_match( self::PLACES[ $key ]['ask'], (string) $question ) ) {
                return $key;
            }
        }
        return null;
    }

    /** Is this event held at the place? */
    private static function at_place( array $e, $place ) {
        if ( 'online' === $place ) {
            return ! empty( $e['online'] );
        }
        $names = array();
        foreach ( $e['terms'] as $list ) {
            foreach ( $list as $name ) {
                $names[] = $name;
            }
        }
        $text = (string) ( $e['where'] ?? '' ) . ' | ' . implode( ' | ', $names ) . ' | ' . (string) $e['title'];
        return (bool) preg_match( self::PLACES[ $place ]['at'], $text );
    }

    /** Online or hybrid, by the calendar's own answer when it has one. */
    private static function is_online( $id ) {
        if ( class_exists( 'SFAF_Online' ) && method_exists( 'SFAF_Online', 'is_online' ) ) {
            if ( SFAF_Online::is_online( $id ) ) {
                return true;
            }
            return method_exists( 'SFAF_Online', 'is_hybrid' ) && SFAF_Online::is_hybrid( $id );
        }
        return '1' === (string) get_post_meta( $id, '_uc_online', true );
    }

    /* ============================== RECORDS =============================== */

    /**
     * Records for the model and the card, one per series (its next date, with the
     * dates after it listed), capped at $limit.
     */
    private static function to_records( array $events, $limit, array $all, $labels_only = false ) {
        // Later dates of every series, from the full upcoming list.
        $dates_by_series = array();
        foreach ( $all as $e ) {
            if ( '' !== self::repeat_key( $e ) ) {
                $dates_by_series[ self::repeat_key( $e ) ][] = $e;
            }
        }

        $seen = array();
        $out  = array();
        foreach ( $events as $e ) {
            $key = self::repeat_key( $e );
            if ( '' !== $key ) {
                if ( isset( $seen[ $key ] ) ) {
                    continue;
                }
                $seen[ $key ] = true;
            }
            $rec = self::record( $e, '' !== $key ? ( $dates_by_series[ $key ] ?? array() ) : array(), $labels_only );
            if ( null !== $rec ) {
                $out[] = $rec;
            }
            if ( count( $out ) >= $limit ) {
                break;
            }
        }
        return $out;
    }

    /**
     * One event as a record in the shared schema, or null without an https address.
     * $labels_only: for the unmatched candidate list, the model sees only the calendar
     * labels as content (the card still gets everything).
     */
    private static function record( array $e, array $series_dates, $labels_only = false ) {
        $id  = $e['id'];
        $url = (string) get_permalink( $id );
        if ( ! preg_match( '#^https://#i', $url ) ) {
            return null;
        }

        $location = self::location( $id );
        $short    = function_exists( 'sfaf_event_location_short' ) ? self::plain( sfaf_event_location_short( $id ) ) : $location;

        $facts = array();
        foreach ( self::taxonomies() as $tax => $label ) {
            if ( ! empty( $e['terms'][ $tax ] ) ) {
                $facts[] = $label . ': ' . implode( ', ', $e['terms'][ $tax ] ) . '.';
            }
        }
        $labels = implode( ' ', $facts );
        if ( function_exists( 'sfaf_event_format_line' ) ) {
            $format = self::plain( sfaf_event_format_line( $id ) );
            if ( '' !== $format ) {
                $facts[] = $format . '.';
            }
        }
        $cost = function_exists( 'sfaf_event_cost' ) ? self::plain( sfaf_event_cost( $id ) ) : self::plain( get_post_meta( $id, '_uc_cost', true ) );
        if ( '' !== $cost ) {
            $facts[] = 'Cost: ' . $cost . '.';
        }
        if ( function_exists( 'sfaf_event_age_restriction' ) ) {
            $age = self::plain( sfaf_event_age_restriction( $id ) );
            if ( '' !== $age ) {
                $facts[] = 'Ages: ' . $age . '.';
            }
        }
        $contact = function_exists( 'sfaf_event_public_contact' ) ? self::plain( sfaf_event_public_contact( $id ) ) : '';
        if ( '' !== $contact ) {
            $facts[] = 'Public contact: ' . $contact . '.';
        }
        $registers = ( function_exists( 'sfaf_event_takes_rsvps' ) && sfaf_event_takes_rsvps( $id ) )
            || ( function_exists( 'sfaf_event_rsvp_url' ) && '' !== sfaf_event_rsvp_url( $id ) );
        if ( $registers ) {
            $facts[] = 'Registration: through the event page.';
        }

        $later       = array();
        $later_sched = array();
        foreach ( $series_dates as $s ) {
            if ( $s['id'] !== $id && array( $s['date'], $s['start'] ) > array( $e['date'], $e['start'] ) ) {
                $later[]       = self::when( $s['id'], false );
                $later_sched[] = self::sched( $s['id'] );
                if ( count( $later ) >= self::ALSO_ON ) {
                    break;
                }
            }
        }
        if ( $later ) {
            $facts[] = 'Next dates after this one: ' . implode( '; ', $later ) . '.';
        }

        $desc  = $e['text'];
        $words = preg_split( '/\s+/u', $desc, -1, PREG_SPLIT_NO_EMPTY );
        if ( count( $words ) > self::DESC_WORDS ) {
            $desc = implode( ' ', array_slice( $words, 0, self::DESC_WORDS ) ) . ' …';
        }

        $image = function_exists( 'sfaf_event_image_url' ) ? (string) sfaf_event_image_url( $id ) : (string) get_the_post_thumbnail_url( $id, 'large' );
        $when  = self::when( $id, true );

        return array(
            'id'             => 'evt-' . $id,
            'title'          => $e['title'],
            'url'            => $url,
            'source'         => 'resources.sfaf.org',
            'type'           => 'event',
            'date'           => $when,
            'location'       => $location,
            'location_short' => $short,
            'content'        => $labels_only ? $labels : trim( implode( ' ', $facts ) . ( '' !== $desc ? ' ' . $desc : '' ) ),
            'og'             => array(
                'title'       => $e['title'],
                'description' => $desc,
                'image'       => '' !== $image ? $image : null,
            ),
            // For the list and the card the widget shows (1.32.0), formatted after the
            // model has answered, in its language. Never sent to the model.
            'sched'          => self::sched( $id ),
            'later_sched'    => $later_sched,
            'organizers'     => array_values( (array) ( $e['terms']['uc_organizer'] ?? array() ) ),
        );
    }

    /* ======================= WHAT THE VISITOR SEES (1.32.0) ================== */

    /** The raw schedule of one occurrence: date, last day, start, end. */
    private static function sched( $id ) {
        return array(
            'date'  => (string) get_post_meta( $id, '_uc_event_date', true ),
            'last'  => (string) get_post_meta( $id, '_uc_end_date', true ),
            'start' => (string) get_post_meta( $id, '_uc_start_time', true ),
            'end'   => (string) get_post_meta( $id, '_uc_end_time', true ),
        );
    }

    const ES_MONTHS = array( 1 => 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre' );
    const ES_DAYS   = array( 'domingo', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado' );

    /**
     * A day as the brand guide writes an upcoming one: "Tuesday, December 1", no
     * year, no ordinal. Spanish: "martes, 1 de diciembre". $with_day false drops
     * the weekday ("December 1", "1 de diciembre").
     */
    public static function day_label( $ymd, $lang = 'en', $with_day = true ) {
        if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $ymd ) ) {
            return (string) $ymd;
        }
        // The date is a calendar day, not a moment: read at noon UTC, formatted in UTC.
        $utc = new DateTimeZone( 'UTC' );
        $ts  = ( new DateTimeImmutable( $ymd . ' 12:00:00', $utc ) )->getTimestamp();
        if ( 'es' === $lang ) {
            $day = self::ES_DAYS[ (int) wp_date( 'w', $ts, $utc ) ];
            $out = wp_date( 'j', $ts, $utc ) . ' de ' . self::ES_MONTHS[ (int) wp_date( 'n', $ts, $utc ) ];
            return $with_day ? $day . ', ' . $out : $out;
        }
        return wp_date( $with_day ? 'l, F j' : 'F j', $ts, $utc );
    }

    /**
     * A clock range in the brand style: "9–10:30 am", "11 am–1 pm", "6 pm", ":00"
     * dropped, the first am/pm left out when both match. The calendar's own
     * sfaf_ap_time_range() when it is there, so the chat and the event page agree.
     * Spanish "a. m." and "p. m.", as the calendar writes them.
     */
    public static function clock_label( $start, $end, $lang = 'en' ) {
        $start = trim( (string) $start );
        $end   = trim( (string) $end );
        if ( '' === $start ) {
            return '';
        }
        if ( function_exists( 'sfaf_ap_time_range' ) ) {
            $s = (string) sfaf_ap_time_range( $start, $end, '', $lang );
            if ( '' !== $s ) {
                return self::plain( $s );
            }
        }
        $one = function ( $hm, $meridiem ) use ( $lang ) {
            if ( ! preg_match( '/^(\d{1,2}):(\d{2})/', $hm, $m ) ) {
                return '';
            }
            $h  = (int) $m[1];
            $ap = $h >= 12 ? ( 'es' === $lang ? 'p. m.' : 'pm' ) : ( 'es' === $lang ? 'a. m.' : 'am' );
            $h  = 0 === $h % 12 ? 12 : $h % 12;
            $c  = '00' === $m[2] ? (string) $h : $h . ':' . $m[2];
            return $meridiem ? $c . ' ' . $ap : $c;
        };
        if ( '' === $end ) {
            return $one( $start, true );
        }
        $same = ( (int) $start >= 12 ) === ( (int) $end >= 12 );
        return $one( $start, ! $same ) . "\xE2\x80\x93" . $one( $end, true );
    }

    /**
     * When one occurrence is, for the list and the card: "Tomorrow, Wednesday,
     * November 25, 1:30–3:30 pm". Today or Tomorrow (Hoy, Mañana) in front when
     * it is; a multi-day event "Saturday, December 5 to Sunday, December 6".
     */
    public static function display_when( array $s, $lang = 'en', $relative = true ) {
        $date = (string) ( $s['date'] ?? '' );
        $out  = self::day_label( $date, $lang );
        $last = (string) ( $s['last'] ?? '' );
        if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $last ) && $last > $date ) {
            $out .= ( 'es' === $lang ? ' al ' : ' to ' ) . self::day_label( $last, $lang );
        }
        $clock = self::clock_label( $s['start'] ?? '', $s['end'] ?? '', $lang );
        if ( '' !== $clock ) {
            $out .= ', ' . $clock;
        }
        if ( $relative ) {
            $tz    = wp_timezone();
            $today = wp_date( 'Y-m-d', null, $tz );
            $tmrw  = ( new DateTimeImmutable( 'now', $tz ) )->modify( '+1 day' )->format( 'Y-m-d' );
            if ( $date === $today ) {
                $out = ( 'es' === $lang ? 'Hoy, ' : 'Today, ' ) . $out;
            } elseif ( $date === $tmrw ) {
                $out = ( 'es' === $lang ? 'Mañana, ' : 'Tomorrow, ' ) . $out;
            }
        }
        // A line of its own starts with a capital, in Spanish too ("Martes, 1 de diciembre").
        return mb_strtoupper( mb_substr( $out, 0, 1 ) ) . mb_substr( $out, 1 );
    }

    /**
     * The card's one line for a repeating event's later dates (1.32.0): "Also on
     * December 2, 9 and 16, same time". The month is written once for a run of
     * dates in it; no Oxford comma. When a later date has another time, each date
     * carries its own: "Also on December 2, 6–8 pm; December 9, 7–9 pm and
     * December 16, 6–8 pm". Spanish: "También el 2, 9 y 16 de diciembre, a la
     * misma hora" (REVIEW:spanish). '' with no later dates.
     */
    public static function also_line( array $main, array $later, $lang = 'en' ) {
        if ( array() === $later ) {
            return '';
        }
        $es    = 'es' === $lang;
        $and   = $es ? ' y ' : ' and ';
        $clock = function ( $s ) use ( $lang ) {
            return self::clock_label( $s['start'] ?? '', $s['end'] ?? '', $lang );
        };
        $same = true;
        foreach ( $later as $s ) {
            if ( $clock( $s ) !== $clock( $main ) ) {
                $same = false;
                break;
            }
        }
        $join = function ( array $items, $sep ) use ( $and ) {
            $last = array_pop( $items );
            return array() === $items ? $last : implode( $sep, $items ) . $and . $last;
        };

        if ( ! $same ) {
            $items = array();
            foreach ( $later as $s ) {
                $c       = $clock( $s );
                $items[] = self::day_label( $s['date'], $lang, false ) . ( '' !== $c ? ', ' . $c : '' );
            }
            return ( $es ? 'También el ' : 'Also on ' ) . $join( $items, '; ' );
        }

        // Same time: the month once per run of dates in it.
        $items = array();
        $n     = count( $later );
        foreach ( $later as $i => $s ) {
            // Y-m-d, so the month and day are read straight from the string.
            $month = (int) substr( $s['date'], 5, 2 );
            $day   = (string) (int) substr( $s['date'], 8, 2 );
            $prev  = $i > 0 ? (int) substr( $later[ $i - 1 ]['date'], 5, 2 ) : 0;
            $next  = $i < $n - 1 ? (int) substr( $later[ $i + 1 ]['date'], 5, 2 ) : 0;
            if ( $es ) {
                // Spanish puts the month after the run: "30 de noviembre, 7 y 14 de diciembre".
                $items[] = $day . ( $next !== $month ? ' de ' . self::ES_MONTHS[ $month ] : '' );
            } else {
                $items[] = ( $prev !== $month ? self::day_label( $s['date'], 'en', false ) : $day );
            }
        }
        $tail = '' !== $clock( $main ) ? ( $es ? ', a la misma hora' : ', same time' ) : '';
        return ( $es ? 'También el ' : 'Also on ' ) . $join( $items, ', ' ) . $tail;
    }

    /** The calendar page, for "see all dates" and for every uncertain match. */
    public static function calendar_record() {
        $url = function_exists( 'sfaf_calendar_home_url' ) ? (string) sfaf_calendar_home_url() : '';
        if ( ! preg_match( '#^https://#i', $url ) ) {
            $url = (string) get_post_type_archive_link( self::POST_TYPE );
        }
        $url = (string) apply_filters( 'sfaf_chat_calendar_url', $url );
        if ( ! preg_match( '#^https://#i', $url ) ) {
            return null;
        }
        return array(
            'id'      => self::CALENDAR_ID,
            'title'   => 'SFAF events calendar',
            'url'     => $url,
            'source'  => 'resources.sfaf.org',
            'type'    => 'page',
            'content' => 'The full calendar of upcoming SFAF events, with dates, times, locations and registration.',
        );
    }

    /* ============================== READERS =============================== */

    private static function is_cancelled( $id ) {
        if ( class_exists( 'SFAF_Cancellation' ) && SFAF_Cancellation::is_cancelled( $id ) ) {
            return true;
        }
        // "Set" means set: any value but empty or 0.
        $v = (string) get_post_meta( $id, '_uc_cancelled', true );
        return '' !== $v && '0' !== $v;
    }

    private static function is_private( $id ) {
        if ( class_exists( 'SFAF_Privacy' ) ) {
            return SFAF_Privacy::is_private( $id );
        }
        return '1' === (string) get_post_meta( $id, '_uc_private', true );
    }

    /** Over already today? Only the calendar knows its own end rules. */
    private static function has_ended( $id ) {
        return function_exists( 'sfaf_event_has_ended' ) && sfaf_event_has_ended( $id );
    }

    private static function description( $id ) {
        if ( function_exists( 'sfaf_event_description_text' ) ) {
            return self::plain( sfaf_event_description_text( $id ) );
        }
        return self::plain( wp_strip_all_tags( (string) get_post_field( 'post_content', $id ) ) );
    }

    private static function location( $id ) {
        if ( function_exists( 'sfaf_event_location' ) ) {
            return self::plain( sfaf_event_location( $id ) );
        }
        return self::plain( get_post_meta( $id, '_uc_location', true ) );
    }

    /**
     * "Today, Tuesday, November 10, 2026, 6–8 pm": the date as the calendar writes
     * it, with Today or Tomorrow in front when it is, so the model can answer
     * "anything tonight?" without counting days.
     */
    private static function when( $id, $relative ) {
        $date  = (string) get_post_meta( $id, '_uc_event_date', true );
        $last  = (string) get_post_meta( $id, '_uc_end_date', true );
        $start = (string) get_post_meta( $id, '_uc_start_time', true );
        $end   = (string) get_post_meta( $id, '_uc_end_time', true );

        $fmt_date = function ( $ymd ) {
            if ( function_exists( 'sfaf_ap_date' ) ) {
                $s = (string) sfaf_ap_date( $ymd, 'full' );
                if ( '' !== $s ) {
                    return $s;
                }
            }
            $ts = strtotime( $ymd . ' 12:00:00' );
            return $ts ? wp_date( 'l, F j, Y', $ts, wp_timezone() ) : $ymd;
        };

        $out = $fmt_date( $date );
        if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $last ) && $last > $date ) {
            $out .= ' to ' . $fmt_date( $last );
        }

        if ( '' !== $start ) {
            $clock = function_exists( 'sfaf_ap_time_range' ) ? (string) sfaf_ap_time_range( $start, $end ) : '';
            if ( '' === $clock ) {
                $clock = $start . ( '' !== $end ? "\xE2\x80\x93" . $end : '' );
            }
            $out .= ', ' . $clock;
        }

        if ( $relative ) {
            $tz    = wp_timezone();
            $today = wp_date( 'Y-m-d', null, $tz );
            $tmrw  = ( new DateTimeImmutable( 'now', $tz ) )->modify( '+1 day' )->format( 'Y-m-d' );
            if ( $date === $today ) {
                $out = 'Today, ' . $out;
            } elseif ( $date === $tmrw ) {
                $out = 'Tomorrow, ' . $out;
            }
        }
        return self::plain( $out );
    }

    /** Entities decoded, whitespace collapsed, em dashes out. */
    private static function plain( $text ) {
        $text = html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        $text = trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
        return SFAF_Chat_Core::no_em_dash( $text );
    }
}
