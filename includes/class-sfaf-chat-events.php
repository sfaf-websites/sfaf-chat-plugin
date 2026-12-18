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

    /*
     * WHAT THE CHAT SHOWS (1.37.5). At most SHOW_MAX events under one reply; past it
     * the chat says how many more there are, itself. Which list a question gets is
     * decided here from its date range and topic, never by the model:
     *   day    one day, no topic: that day's events, soonest first, all of them
     *          shown (up to SHOW_MAX), then "There are X more events that day."
     *   count  several days, no topic ("this week", "next month"): no list, the
     *          exact count and the calendar. "This weekend" is listed when it holds
     *          SHOW_MAX or fewer. Exactly one event is always its card.
     *   topic  a topic or a place, with or without a date: matching events soonest
     *          first, the model's pick by id, then "There are X more coming up."
     */
    const SHOW_MAX = 6;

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
        // 1.37.5: parts of a day, so "Saturday morning" is a day, not a topic.
        'morning', 'afternoon', 'evening', 'noon', 'tarde', 'two', 'dos',
    );

    /*
     * Words that ask, never name a subject (1.37.5). "Anything happening this week?"
     * made "anything" a topic, and one event whose description said it was the whole
     * answer. Compared after tokenize(), which folds a trailing s on longer words and
     * drops its stopwords first ("estas" arrives as "esta"). A filler word missed here
     * still can't shrink a date question: see the strong-match rule in find().
     */
    const FILLER_WORDS = array(
        'anything', 'something', 'everything', 'stuff', 'thing', 'show', 'list', 'see', 'look',
        'looking', 'check', 'offer', 'offering', 'available', 'plan', 'planned', 'around', 'lineup',
        'agenda', 'whats', 'happen', 'happens', 'taking', 'place', 'held', 'attend', 'join', 'go',
        'fun', 'good', 'great', 'interesting', 'cool', 'lot', 'many', 'people', 'folk', 'folks',
        'let', 'give', 'share', 'recommend', 'suggest', 'right', 'should', 'might', 'maybe',
        'qué', 'hay', 'algo', 'tienen', 'tiene', 'tenemos', 'ver', 'mostrar', 'muestra',
        'muéstrame', 'muestrame', 'lista', 'pasando', 'pasa', 'ofrecen', 'cuáles', 'cuale',
        'cuál', 'cual', 'dónde', 'donde', 'cuándo', 'cuando', 'hacer', 'puedo', 'ir', 'asistir',
        'plane', 'esta', 'este', 'esto', 'estos', 'gente', 'personas', 'persona',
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
    public static function for_question( $question, array $user_turns = array(), $categories = null ) {
        $none = array( 'events' => array(), 'candidates' => array(), 'calendar' => null, 'note' => '', 'organizers' => array(), 'eventish' => false );
        if ( ! self::available() ) {
            return $none;
        }
        // A profile's event categories (1.37.6): null for all. The cache stays whole;
        // the events are narrowed after it is read, every time.
        self::$only_cats = is_array( $categories ) ? array_map( 'intval', $categories ) : null;
        try {
            $out = self::find( $question, $user_turns );
        } finally {
            self::$only_cats = null;
        }
        // Whether the message asks about events in its own words (1.37.0), so the
        // endpoint can hold the reply to what was shown: never a list intro with
        // nothing under it. A follow-up that names no event word ("what time does it
        // start?") is not.
        $out['eventish'] = isset( $out['eventish'] )
            ? (bool) $out['eventish']
            : self::is_eventish( SFAF_Chat_Core::tokenize( $question ) );
        return $out;
    }

    /** The calendar categories (uc_event_category term ids) this question may use, or null. */
    private static $only_cats = null;

    /** Events in the profile's categories (1.37.6), or all of them. */
    private static function only( array $events ) {
        if ( null === self::$only_cats ) {
            return $events;
        }
        $want = self::$only_cats;
        return array_values( array_filter( $events, function ( $e ) use ( $want ) {
            $have = array_keys( (array) ( $e['terms']['uc_event_category'] ?? array() ) );
            return array() !== array_intersect( array_map( 'intval', $have ), $want );
        } ) );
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

        $raw = self::upcoming();
        $all = self::only( $raw );
        if ( array() === $all ) {
            return $eventish
                ? array( 'events' => array(), 'candidates' => array(), 'calendar' => self::calendar_record(), 'note' => 'There are no upcoming events on the calendar right now. Say so plainly, and point to the events calendar.', 'eventish' => true, 'display' => 'none' )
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
        $scan  = $raw;   // what the calendar returned, for "did the scan cover the window?"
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
                    'display'    => 'none',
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
                        'display'    => 'none',
                    );
                }
            }
        }

        $match = self::match( $all, $tokens );

        /*
         * WITH A DATE NAMED, ONLY A TITLE OR LABEL MAKES A TOPIC (1.37.5). A word the
         * filler list misses ("Show me events this week") found one event's description
         * and that one event was the whole answer. A real subject names a title or a
         * calendar label ("Spanish" is Programa Latino); a word that only turns up in a
         * description is dropped, and the question is a date question. Only on a
         * message about events: "Is there yoga on Saturday?" still finds the one class
         * whose description says yoga.
         */
        if ( $eventish && null !== $window && array() !== $match['events'] && 0 === $match['strong'] ) {
            $match = array( 'events' => array(), 'why' => '', 'hit_names' => array(), 'strong' => 0 );
        }

        // A follow-up ("what time does it start?") names nothing; the subject is
        // earlier in the thread. Only when this message is about events, or names no
        // subject of its own (1.30.0; was "two words or fewer"), so an unrelated new
        // question stays unrelated: with stems, "How do I donate?" after "Where can I
        // get tested?" would otherwise pull in the calendar's testing events.
        // 1.37.5: never when this message names its own date ("What's on this week?"
        // after "events on Saturday" kept only events with "Saturday" in them), and an
        // earlier message lends its subject, never its day or date words.
        if ( null === $window && array() === $match['events'] && ( $eventish || array() === self::meaningful( $tokens ) ) ) {
            $prior     = array();
            $prior_raw = array();
            foreach ( array_slice( $user_turns, -2 ) as $t ) {
                $tt        = SFAF_Chat_Core::tokenize( $t );
                $prior_raw = array_merge( $prior_raw, $tt );
                $prior     = array_merge( $prior, self::without_date_words( $tt, $t ) );
            }
            $prior = array_values( array_unique( $prior ) );
            if ( array() !== $prior ) {
                $match = self::match( $all, $prior );
                if ( array() !== $match['events'] ) {
                    $eventish = true;
                    // The earlier message's date still says when ("what time does it
                    // start?" after "Strut events tomorrow"), as before.
                    $window = self::window( array_values( array_unique( $prior_raw ) ), implode( ' ', array_slice( $user_turns, -2 ) ) );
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
            // With no date: the short list for the model to judge. With a date
            // (1.37.5), an unmatched word is not a topic: the date's events, as a
            // date question, so a filler word can never empty or shrink the answer.
            if ( null === $window && array() !== self::content_tokens( $tokens ) ) {
                return self::candidates( $all, null );
            }
            // "What's coming up?" with no topic: the next events, in order.
            $general = true;
            $match   = array( 'events' => $all, 'why' => '', 'hit_names' => array(), 'strong' => 0 );
        }

        // Soonest first, always (1.37.5; 1.30.0 put title and label matches first).
        $picked = self::soonest( $match['events'] );
        $more_note = ' The chat shows at most ' . self::SHOW_MAX . ' and tells the visitor itself how many more there are: never give a number of events, and never say there are more.';

        /*
         * A DATE AND NO TOPIC (1.37.5): the server decides what is shown. One day: its
         * events, all shown up to SHOW_MAX. Several days: the exact count and the
         * calendar, no list; "this weekend" is listed when it holds SHOW_MAX or fewer.
         * One event is its card. Counted from the calendar for the exact range.
         */
        if ( $general && null === $place && null !== $window ) {
            $in    = self::only( self::in_range( $scan, $window['from'], $window['to'] ) );
            $total = count( $in );
            if ( 0 === $total ) {
                return array(
                    'events'     => array(),
                    'candidates' => array(),
                    'calendar'   => self::calendar_record(),
                    'note'       => 'There are no events on the calendar for ' . $window['label'] . '. Say so, and point to the events calendar for other dates.',
                    'display'    => 'none',
                    'window'     => $window,
                );
            }
            $single = $window['from'] === $window['to'];
            $list   = 1 === $total
                || ( 'weekend' === $window['key'] ? $total <= self::SHOW_MAX : $single );
            if ( ! $list ) {
                return array(
                    'events'     => array(),
                    'candidates' => array(),
                    'calendar'   => self::calendar_record(),
                    'note'       => 'There are ' . $total . ' events on the calendar for ' . $window['label'] . ', too many to list. '
                        . 'The chat answers with that number and the events calendar: write one short sentence saying how many there are and that the calendar has them all. Never name, pick or list any of them.',
                    'display'    => 'count',
                    'total'      => $total,
                    'window'     => $window,
                );
            }
            $records = self::to_occurrences( $in, self::SHOW_MAX );
            return array(
                'events'     => $records,
                'candidates' => array(),
                'calendar'   => self::calendar_record(),
                'note'       => 'Not matched to a topic: these are the events on the calendar for ' . $window['label'] . ', soonest first. The chat shows all of them under your answer whatever you pick: put every id in "event_ids" and write one short lead sentence.'
                    . ( $total > count( $records ) ? $more_note : '' ),
                'display'    => 'day',
                'total'      => $total,
                'window'     => $window,
                'organizers' => array(),
                'topics'     => array(),
            );
        }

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
                        ? 'There are ' . $total . ' matching upcoming events and only the first ' . count( $records ) . ' are listed. '
                        : 'These are ALL the matching upcoming events. ' )
                    . 'A repeating event is listed once, at its next date, with the dates after it. ' . self::ORDER_NOTE
                    . ( $total > self::SHOW_MAX ? $more_note : '' )
                    . ( null !== $place ? ' Only events ' . self::PLACES[ $place ]['label'] . ' are listed.' : '' ),
                'organizers' => self::organizers( $picked, $match ),
                'topics'     => (array) ( $match['hit_names'] ?? array() ),
                'display'    => 'topic',
                'total'      => $total,
                'window'     => null,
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
                    'display'    => 'none',
                    'window'     => $window,
                );
            }
        }

        // A window or a place names what to list, so each date in it is listed
        // (1.37.0: "what's on tomorrow?" listed one per series before).
        $records = null !== $window
            ? self::to_occurrences( $picked, self::WINDOW_SENT )
            : self::to_records( $picked, ( $general && null === $place ) ? self::GENERAL_SENT : self::MAX_SENT, $all );
        $total   = null !== $window ? count( $picked ) : self::distinct( $picked );
        $more    = $total > count( $records );

        $place_note = null !== $place ? ' Only events ' . self::PLACES[ $place ]['label'] . ' are listed.' : '';
        $note = $general
            ? 'Not matched to a topic: these are simply the next events on the calendar' . ( null !== $window ? ' for ' . $window['label'] : '' ) . '. Show them all.'
                . ( $more && ( null !== $window || null !== $place ) ? $more_note : '' )
            : 'Matched to the question by ' . $match['why'] . '. ' . self::ORDER_NOTE
                . ( $total > self::SHOW_MAX ? $more_note : '' );

        // "What's coming up?" with no topic, place or date keeps 1.32.0: the model's
        // pick of the next few. A place counts as a topic (1.37.5).
        $display = ( $general && null === $place ) ? '' : 'topic';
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
            'display'    => $display,
            'total'      => $total,
            'window'     => $window,
        );
    }

    // How a matched list is ordered, for the model (1.30.0).
    const ORDER_NOTE = 'Order: soonest first. Put every one that fits in "event_ids", in this order.';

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
        $day    = self::now()->format( 'Y-m-d' );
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

    /**
     * Every listed occurrence in a date range, soonest first (1.37.5): what a count or
     * a one-day list is made of. From the upcoming list when it reaches past the end
     * of the range (it stops at MAX_SCAN), else asked of the database for that range
     * alone, so "next month" is counted exactly however full the calendar is.
     */
    private static function in_range( array $scan, $from, $to ) {
        $last = end( $scan );
        if ( count( $scan ) < self::MAX_SCAN || ( is_array( $last ) && $last['date'] > $to ) ) {
            return array_values( array_filter( $scan, function ( $e ) use ( $from, $to ) {
                return $e['date'] >= $from && $e['date'] <= $to;
            } ) );
        }
        return self::query_upcoming( max( $from, self::now()->format( 'Y-m-d' ) ), $to );
    }

    /** The query itself, uncached. With $to, that range only and no cap. */
    private static function query_upcoming( $from = null, $to = null ) {
        $cancel_key  = class_exists( 'SFAF_Cancellation' ) ? SFAF_Cancellation::META : '_uc_cancelled';
        $private_key = class_exists( 'SFAF_Privacy' ) ? SFAF_Privacy::META : '_uc_private';

        // The calendar stores dates in the site timezone, so "today" is taken there,
        // exactly as its own listings do.
        $today = null !== $from ? (string) $from : self::now()->format( 'Y-m-d' );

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
            'posts_per_page'      => null !== $to ? -1 : self::MAX_SCAN,
            'no_found_rows'       => true,
            'ignore_sticky_posts' => true,
            'meta_key'            => '_uc_event_date',
            'orderby'             => 'meta_value',
            'order'               => 'ASC',
            'meta_query'          => array_merge(
                array(
                    'relation' => 'AND',
                    array( 'key' => '_uc_event_date', 'value' => $today, 'compare' => '>=', 'type' => 'DATE' ),
                    $absent_or_not( $private_key ),
                    $absent_or_not( $cancel_key ),
                ),
                null !== $to ? array( array( 'key' => '_uc_event_date', 'value' => (string) $to, 'compare' => '<=', 'type' => 'DATE' ) ) : array()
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
        $none  = array( 'events' => array(), 'why' => '', 'hit_names' => array(), 'strong' => 0 );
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
            // How many matched by title or calendar label (1.37.5). With a date named,
            // a description or location alone is not a topic: see find().
            'strong'    => count( array_filter( $hits, function ( $h ) {
                return 0 === $h[0];
            } ) ),
        );
    }

    /**
     * These events soonest first (1.37.5): date, then start time, as the calendar
     * lists them. What the chat shows is always in this order.
     */
    private static function soonest( array $events ) {
        usort( $events, function ( $a, $b ) {
            return array( $a['date'], $a['start'] ?: '99', $a['id'] ) <=> array( $b['date'], $b['start'] ?: '99', $b['id'] );
        } );
        return $events;
    }

    private static function is_eventish( array $tokens ) {
        return array() !== array_intersect( $tokens, self::EVENT_WORDS );
    }

    /** Tokens that name a subject: not event, time or filler words. */
    private static function content_tokens( array $tokens ) {
        return array_values( array_diff( $tokens, self::EVENT_WORDS, self::TIME_WORDS, self::FILLER_WORDS ) );
    }

    /** Words in a term name that could identify it. */
    private static function meaningful( array $tokens ) {
        return array_values( array_diff( $tokens, self::EVENT_WORDS, self::TIME_WORDS, self::GENERIC_WORDS, self::FILLER_WORDS ) );
    }

    /**
     * Day and date words of a message (1.37.5): week days, months, numbers and the
     * words of any date range it names. Taken out of an earlier message before its
     * words are borrowed as a follow-up's subject, so "Saturday" is never a topic.
     */
    private static function without_date_words( array $tokens, $text ) {
        $drop = array();
        foreach ( self::WEEKDAYS as $names ) {
            $drop = array_merge( $drop, $names );
        }
        foreach ( self::MONTHS as $names ) {
            $drop = array_merge( $drop, $names );
        }
        $w = self::window( $tokens, $text );
        if ( null !== $w ) {
            $drop = array_merge( $drop, (array) $w['used'] );
        }
        return array_values( array_filter( array_diff( $tokens, $drop ), function ( $t ) {
            return ! preg_match( '/^\d+(?:st|nd|rd|th)?$/', $t );
        } ) );
    }

    /**
     * Now, in the site's time zone. Tests move it with the sfaf_chat_events_now filter
     * (a date-time string, site time); live it is the clock.
     */
    public static function now() {
        $tz = wp_timezone();
        $at = apply_filters( 'sfaf_chat_events_now', '' );
        if ( is_string( $at ) && '' !== $at ) {
            try {
                return new DateTimeImmutable( $at, $tz );
            } catch ( Exception $e ) {
                // Fall through to the clock.
            }
        }
        return new DateTimeImmutable( 'now', $tz );
    }

    /** Whether a test moved the clock: the calendar's own "has ended" reads the real one. */
    private static function clock_moved() {
        $at = apply_filters( 'sfaf_chat_events_now', '' );
        return is_string( $at ) && '' !== $at;
    }

    /**
     * A date window named in the question, worked out here so the model never has
     * to: today, tonight, tomorrow, this week, the weekend, next week, this week and
     * next, this month, next month, a week day ("Thursday next week") or a date.
     * English and Spanish. null when none is named.
     *
     * "key" says which kind (1.37.5), for what the chat shows and how it words it:
     * today, tomorrow, weekend, this_week, next_week, both_weeks, this_month,
     * next_month, day (a week day or a date).
     *
     * @return array{from:string,to:string,label:string,used:string[],key:string}|null
     */
    private static function window( array $tokens, $question = '' ) {
        $has = array_flip( $tokens );
        $now = self::now();
        $d   = function ( DateTimeImmutable $x ) {
            return $x->format( 'Y-m-d' );
        };
        $span = function ( DateTimeImmutable $from, DateTimeImmutable $to, $label, $key, array $used = array() ) use ( $d ) {
            return array( 'from' => $d( $from ), 'to' => $d( $to ), 'label' => $label, 'used' => $used, 'key' => $key );
        };
        $next = isset( $has['next'] ) || isset( $has['próxima'] ) || isset( $has['proxima'] ) || isset( $has['próximo'] ) || isset( $has['proximo'] );
        $dow  = (int) $now->format( 'N' );   // 1 Mon .. 7 Sun
        $sunday = 7 === $dow ? $now : $now->modify( 'next sunday' );

        // A named date (1.37.0): "December 12", "Dec. 12th", "12 de diciembre", "12/12".
        $named = self::named_date( (string) $question, $now );
        if ( null !== $named ) {
            return $span( $named['date'], $named['date'], $named['date']->format( 'l, F j' ), 'day', $named['used'] );
        }

        if ( isset( $has['today'] ) || isset( $has['tonight'] ) || isset( $has['hoy'] ) ) {
            return $span( $now, $now, 'today', 'today' );
        }
        // "mañana" is tomorrow, unless it is "la mañana" / "por la mañana" (the morning).
        if ( isset( $has['tomorrow'] ) || ( ( isset( $has['mañana'] ) || isset( $has['manana'] ) )
            && ! preg_match( '/\b(la|esta|cada)\s+ma[nñ]ana\b/iu', (string) $question ) ) ) {
            $t = $now->modify( '+1 day' );
            return $span( $t, $t, 'tomorrow', 'tomorrow' );
        }

        // A week day, found first, so "Thursday next week" is that one day (1.37.5).
        $weekday = null;
        foreach ( self::WEEKDAYS as $n => $names ) {
            foreach ( $names as $w ) {
                if ( isset( $has[ $w ] ) ) {
                    $weekday = $n;
                    break 2;
                }
            }
        }
        $week = isset( $has['week'] ) || isset( $has['semana'] );

        if ( isset( $has['weekend'] ) || ( isset( $has['fin'] ) && isset( $has['semana'] ) ) ) {
            $sat = $dow >= 6 ? $now : $now->modify( 'next saturday' );
            $sun = 7 === $dow ? $now : $sat->modify( '+1 day' );
            // "Next weekend" is ambiguous on a weekday; the coming one is taken.
            return $span( $sat, $sun, 'the weekend', 'weekend' );
        }
        if ( null !== $weekday && $week && $next ) {
            $day = $sunday->modify( '+' . $weekday . ' days' );   // Monday of next week is Sunday + 1
            return $span( $day, $day, $day->format( 'l, F j' ), 'day', self::WEEKDAYS[ $weekday ] );
        }
        // This week and next together (1.37.5): "this week or next week", "the next two weeks".
        if ( preg_match( '/\bthis\s+week\b.{0,40}\bnext\s+(?:week|one)\b|\bnext\s+week\b.{0,40}\bthis\s+(?:week|one)\b|\bnext\s+(?:two|2)\s+weeks\b|\besta\s+semana\b.{0,40}\bpr[oó]xima\b|\bpr[oó]ximas\s+(?:dos|2)\s+semanas\b/iu', (string) $question ) ) {
            return $span( $now, $sunday->modify( '+7 days' ), 'this week and next week', 'both_weeks' );
        }
        if ( $week && null === $weekday ) {
            if ( $next ) {
                return $span( $sunday->modify( '+1 day' ), $sunday->modify( '+7 days' ), 'next week', 'next_week' );
            }
            return $span( $now, $sunday, 'this week', 'this_week' );
        }
        if ( isset( $has['month'] ) || isset( $has['mes'] ) ) {
            if ( $next ) {
                $first = $now->modify( 'first day of next month' );
                return $span( $first, $first->modify( 'last day of this month' ), 'next month', 'next_month' );
            }
            return $span( $now, $now->modify( 'last day of this month' ), 'this month', 'this_month' );
        }
        // A day of the week (1.37.0): "on Friday", "this Saturday", "el viernes". The
        // coming one, today included; "next Friday" is ambiguous and taken the same way.
        if ( null !== $weekday ) {
            $day = $dow === $weekday ? $now : $now->modify( 'next ' . self::WEEKDAYS[ $weekday ][0] );
            return $span( $day, $day, $day->format( 'l, F j' ), 'day', self::WEEKDAYS[ $weekday ] );
        }
        return null;
    }

    /**
     * The window as words in a sentence (1.37.5): "next week", "on Saturday,
     * December 12"; Spanish "la próxima semana", "el sábado, 12 de diciembre"
     * (REVIEW:spanish). '' without a window.
     */
    public static function range_words( $window, $lang = 'en' ) {
        if ( ! is_array( $window ) ) {
            return '';
        }
        $es    = 'es' === $lang;
        $words = array(
            'today'      => array( 'today', 'hoy' ),
            'tomorrow'   => array( 'tomorrow', 'mañana' ),
            'weekend'    => array( 'this weekend', 'este fin de semana' ),
            'this_week'  => array( 'this week', 'esta semana' ),
            'next_week'  => array( 'next week', 'la próxima semana' ),
            'both_weeks' => array( 'this week and next week', 'esta semana y la próxima' ),
            'this_month' => array( 'this month', 'este mes' ),
            'next_month' => array( 'next month', 'el próximo mes' ),
        );
        $key = (string) ( $window['key'] ?? '' );
        if ( isset( $words[ $key ] ) ) {
            return $words[ $key ][ $es ? 1 : 0 ];
        }
        $day = self::day_label( (string) $window['from'], $es ? 'es' : 'en' );
        return $es ? 'el ' . $day : 'on ' . $day;
    }

    /**
     * The count reply (1.37.5): "We have 24 events coming up next week. You can find
     * them all on our events calendar." Spanish REVIEW:spanish.
     */
    public static function count_text( $n, $window, $lang = 'en' ) {
        $n = (int) $n;
        if ( 'es' === $lang ) {
            return 'Tenemos ' . $n . ' eventos ' . self::range_words( $window, 'es' ) . '. Puedes verlos todos en nuestro calendario de eventos.';
        }
        return 'We have ' . $n . ' events coming up ' . self::range_words( $window, 'en' ) . '. You can find them all on our events calendar.';
    }

    /**
     * The line after a list that stops at SHOW_MAX (1.37.5). One day: "There are 6
     * more events that day." A topic: "There are 3 more coming up" plus the range
     * when one was named. Spanish REVIEW:spanish.
     */
    public static function more_text( $more, $display, $window, $lang = 'en' ) {
        $more = (int) $more;
        if ( $more < 1 ) {
            return '';
        }
        $es  = 'es' === $lang;
        $one = 1 === $more;
        if ( 'day' === $display ) {
            if ( $es ) {
                return $one ? 'Hay 1 evento más ese día.' : 'Hay ' . $more . ' eventos más ese día.';
            }
            return $one ? 'There is 1 more event that day.' : 'There are ' . $more . ' more events that day.';
        }
        $range = self::range_words( $window, $es ? 'es' : 'en' );
        if ( $es ) {
            return ( $one ? 'Hay 1 evento más' : 'Hay ' . $more . ' eventos más' ) . ( '' !== $range ? ' ' . $range : ' próximamente' ) . '.';
        }
        return ( $one ? 'There is 1 more coming up' : 'There are ' . $more . ' more coming up' ) . ( '' !== $range ? ' ' . $range : '' ) . '.';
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
            $today = self::now()->format( 'Y-m-d' );
            $tmrw  = self::now()->modify( '+1 day' )->format( 'Y-m-d' );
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
        return ! self::clock_moved() && function_exists( 'sfaf_event_has_ended' ) && sfaf_event_has_ended( $id );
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
            $today = self::now()->format( 'Y-m-d' );
            $tmrw  = self::now()->modify( '+1 day' )->format( 'Y-m-d' );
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
