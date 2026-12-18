<?php
/**
 * The Profiles screen (1.37.6): a separate chat for another site, such as Cycle to
 * Zero, from this plugin. List, Add (a copy of the default), Edit, Duplicate and
 * Delete (never the default), and each profile's script tag to copy.
 *
 * A profile's look, starter questions, welcome and alerts are edited on their own
 * screens (Appearance, Suggested Questions, Welcome & Alerts) with the profile chosen
 * at the top; this screen links to them. Everything else is here.
 *
 * Administrators only, through SFAF_Chat_Admin::gate(), with a nonce per form. See
 * SFAF_Chat_Profiles for what each setting does.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

class SFAF_Chat_Admin_Profiles {

    const PAGE          = 'sfaf-chat-profiles';
    const ADD_ACTION    = 'sfaf_chat_add_profile';
    const SAVE_ACTION   = 'sfaf_chat_save_profile';
    const DELETE_ACTION = 'sfaf_chat_delete_profile';
    const DRAFT         = 'sfaf_chat_profile_draft_';

    private $admin;

    public function __construct( SFAF_Chat_Admin $admin ) {
        $this->admin = $admin;
    }

    public function register() {
        add_action( 'admin_post_' . self::ADD_ACTION, array( $this, 'add' ) );
        add_action( 'admin_post_' . self::SAVE_ACTION, array( $this, 'save' ) );
        add_action( 'admin_post_' . self::DELETE_ACTION, array( $this, 'delete' ) );
    }

    private function back( array $args = array() ) {
        wp_safe_redirect( add_query_arg( array( 'page' => self::PAGE ) + $args, admin_url( 'admin.php' ) ) );
        exit;
    }

    /* ================================ HANDLERS ============================ */

    /** Add, or Duplicate when "from" names another profile. */
    public function add() {
        $this->admin->gate();
        check_admin_referer( self::ADD_ACTION );
        $post = wp_unslash( $_POST );
        $from = sanitize_key( (string) ( $post['from'] ?? SFAF_Chat_Profiles::DEFAULT_SLUG ) );
        $slug = strtolower( trim( (string) ( $post['slug'] ?? '' ) ) );
        $made = SFAF_Chat_Profiles::create( $slug, (string) ( $post['name'] ?? '' ), '' !== $from ? $from : SFAF_Chat_Profiles::DEFAULT_SLUG );
        if ( true !== $made ) {
            $this->admin->stash_notice( array( 'The profile was not added: ' . $made ), 'error' );
            $this->back( SFAF_Chat_Profiles::DEFAULT_SLUG !== $from ? array( 'duplicate' => $from ) : array() );
        }
        $this->admin->stash_notice( array( 'Profile added as a copy of ' . SFAF_Chat_Profiles::get( $from )['name'] . '. Set what it covers, where it may run and how it looks, then place its script tag.' ), 'success' );
        $this->back( array( 'edit' => $slug ) );
    }

    public function save() {
        $this->admin->gate();
        check_admin_referer( self::SAVE_ACTION );
        $post    = wp_unslash( $_POST );
        $slug    = sanitize_key( (string) ( $post['profile'] ?? '' ) );
        $current = SFAF_Chat_Profiles::get( $slug );
        if ( null === $current ) {
            $this->admin->stash_notice( array( 'That profile no longer exists.' ), 'error' );
            $this->back();
        }
        $result = SFAF_Chat_Profiles::from_input( $post, $current );
        if ( array() !== $result['errors'] ) {
            set_transient( self::DRAFT . get_current_user_id(), array( 'slug' => $slug, 'profile' => $result['profile'] ), 5 * MINUTE_IN_SECONDS );
            $this->admin->stash_notice( array_merge( array( 'Nothing was saved. Please fix these:' ), $result['errors'] ), 'error' );
            $this->back( array( 'edit' => $slug, 'draft' => 1 ) );
        }
        SFAF_Chat_Profiles::save( $slug, $result['profile'] );
        $this->admin->stash_notice( array( 'Profile saved. Pages with its script tag use the change within 5 minutes; answers use it at once.' ), 'success' );
        $this->back( array( 'edit' => $slug ) );
    }

    public function delete() {
        $this->admin->gate();
        check_admin_referer( self::DELETE_ACTION );
        $slug = sanitize_key( wp_unslash( $_POST['profile'] ?? '' ) );
        SFAF_Chat_Profiles::delete( $slug )
            ? $this->admin->stash_notice( array( 'Profile deleted. A script tag still naming it now loads the Default profile, and is refused on sites the Default doesn\'t allow.' ), 'success' )
            : $this->admin->stash_notice( array( 'That profile can\'t be deleted.' ), 'warning' );
        $this->back();
    }

    /* ================================= SCREEN ============================= */

    public function render() {
        $this->admin->gate();
        $edit = isset( $_GET['edit'] ) ? sanitize_key( wp_unslash( $_GET['edit'] ) ) : '';
        ?>
        <div class="wrap sfaf-chat-admin sfaf-chat-profiles">
            <h1>Profiles</h1>
            <?php $this->admin->tabs( self::PAGE ); ?>
            <?php $this->admin->show_notice(); ?>
            <?php
            $p = '' !== $edit ? SFAF_Chat_Profiles::get( $edit ) : null;
            if ( null !== $p ) {
                $this->render_edit( $p );
            } else {
                $this->render_list();
            }
            ?>
        </div>
        <?php
    }

    private function embed( $slug, $id ) {
        $tag = SFAF_Chat_Profiles::embed_tag( $slug );
        ?>
        <div class="sfaf-chat-embed">
            <label class="screen-reader-text" for="<?php echo esc_attr( $id ); ?>">Script tag</label>
            <input type="text" id="<?php echo esc_attr( $id ); ?>" class="large-text code" readonly value="<?php echo esc_attr( $tag ); ?>" onclick="this.select()">
            <button type="button" class="button" data-copy="<?php echo esc_attr( $id ); ?>">Copy</button>
        </div>
        <?php
    }

    private function render_list() {
        $all  = SFAF_Chat_Profiles::all();
        $from = isset( $_GET['duplicate'] ) ? sanitize_key( wp_unslash( $_GET['duplicate'] ) ) : '';
        $from = isset( $all[ $from ] ) ? $from : SFAF_Chat_Profiles::DEFAULT_SLUG;
        ?>
        <div class="sfaf-chat-explain">
            <h2>How this works</h2>
            <p>Each profile is a separate chat, with its own look, welcome, starter questions, alerts, knowledge and features, for one site or program. The <strong>Default</strong> profile is the sfaf.org chat; its script tag is the one already on sfaf.org.</p>
            <p>To put a profile on a site, copy its script tag into that site's footer, and add the site under <strong>Allowed sites</strong> in the profile. The chat refuses to answer on any other site. Crisis replies, urgent exposure, personal health questions, link safety, privacy and logging are the same in every profile and can't be changed here.</p>
        </div>

        <h2>Profiles</h2>
        <table class="widefat striped sfaf-chat-profile-list">
            <thead><tr><th>Name</th><th>Short name</th><th>Script tag</th><th><span class="screen-reader-text">Actions</span></th></tr></thead>
            <tbody>
            <?php foreach ( $all as $slug => $p ) : ?>
                <tr>
                    <td><strong><?php echo esc_html( $p['name'] ); ?></strong></td>
                    <td><code><?php echo esc_html( $slug ); ?></code></td>
                    <td><?php $this->embed( $slug, 'sfaf-embed-' . $slug ); ?></td>
                    <td class="sfaf-chat-profile-actions">
                        <a href="<?php echo esc_url( add_query_arg( array( 'page' => self::PAGE, 'edit' => $slug ), admin_url( 'admin.php' ) ) ); ?>">Edit<span class="screen-reader-text"> <?php echo esc_html( $p['name'] ); ?></span></a> |
                        <a href="<?php echo esc_url( add_query_arg( array( 'page' => self::PAGE, 'duplicate' => $slug ), admin_url( 'admin.php' ) ) . '#sfaf-chat-add' ); ?>">Duplicate<span class="screen-reader-text"> <?php echo esc_html( $p['name'] ); ?></span></a>
                        <?php if ( SFAF_Chat_Profiles::DEFAULT_SLUG !== $slug ) : ?>
                            | <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline" onsubmit="return confirm('Delete this profile? Its look, starter questions and alerts are deleted with it.');">
                                <input type="hidden" name="action" value="<?php echo esc_attr( self::DELETE_ACTION ); ?>">
                                <input type="hidden" name="profile" value="<?php echo esc_attr( $slug ); ?>">
                                <?php wp_nonce_field( self::DELETE_ACTION ); ?>
                                <button type="submit" class="button-link sfaf-chat-delete">Delete<span class="screen-reader-text"> <?php echo esc_html( $p['name'] ); ?></span></button>
                            </form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>

        <h2 id="sfaf-chat-add"><?php echo SFAF_Chat_Profiles::DEFAULT_SLUG === $from ? 'Add a profile' : esc_html( 'Duplicate ' . $all[ $from ]['name'] ); ?></h2>
        <p><?php echo esc_html( 'The new profile starts as a copy of ' . $all[ $from ]['name'] . ': its settings, look and starter questions. Alerts are not copied.' ); ?></p>
        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
            <input type="hidden" name="action" value="<?php echo esc_attr( self::ADD_ACTION ); ?>">
            <input type="hidden" name="from" value="<?php echo esc_attr( $from ); ?>">
            <?php wp_nonce_field( self::ADD_ACTION ); ?>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><label for="sfaf-profile-name">Name</label></th>
                    <td><input type="text" id="sfaf-profile-name" name="name" class="regular-text" maxlength="<?php echo (int) SFAF_Chat_Profiles::MAX_NAME; ?>" required placeholder="Cycle to Zero"></td>
                </tr>
                <tr>
                    <th scope="row"><label for="sfaf-profile-slug">Short name</label></th>
                    <td><input type="text" id="sfaf-profile-slug" name="slug" class="regular-text code" maxlength="30" pattern="[a-z][a-z0-9\-]{1,29}" required placeholder="ctz">
                        <p class="description">Goes in the profile's script tag and can't be changed later. Lowercase letters, numbers and hyphens.</p></td>
                </tr>
            </table>
            <?php submit_button( SFAF_Chat_Profiles::DEFAULT_SLUG === $from ? 'Add profile' : 'Duplicate profile' ); ?>
        </form>
        <?php
    }

    private function render_edit( array $p ) {
        $slug = $p['slug'];
        if ( ! empty( $_GET['draft'] ) ) {
            $draft = get_transient( self::DRAFT . get_current_user_id() );
            delete_transient( self::DRAFT . get_current_user_id() );
            if ( is_array( $draft ) && ( $draft['slug'] ?? '' ) === $slug && is_array( $draft['profile'] ?? null ) ) {
                $p = array_merge( $p, $draft['profile'] );
            }
        }
        $link = function ( $page, $text ) use ( $slug ) {
            $args = array( 'page' => $page );
            if ( SFAF_Chat_Profiles::DEFAULT_SLUG !== $slug ) {
                $args['profile'] = $slug;
            }
            return '<a href="' . esc_url( add_query_arg( $args, admin_url( 'admin.php' ) ) ) . '">' . esc_html( $text ) . '</a>';
        };
        $lanes = SFAF_Chat_Profiles::site_lanes();
        $cats  = SFAF_Chat_Profiles::event_categories();
        $teams = array_column( SFAF_Chat_Contact::teams_for_model(), 'team' );
        $was   = SFAF_Chat_Profiles::current_slug();
        SFAF_Chat_Profiles::use_profile( $slug );
        $cache = SFAF_Chat_Prompt_Cache::status_line();
        SFAF_Chat_Profiles::use_profile( $was );
        ?>
        <p><a href="<?php echo esc_url( add_query_arg( array( 'page' => self::PAGE ), admin_url( 'admin.php' ) ) ); ?>">&larr; All profiles</a></p>
        <h2><?php echo esc_html( 'Edit ' . $p['name'] ); ?> <code><?php echo esc_html( $slug ); ?></code></h2>

        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="sfaf-chat-profile" autocomplete="off">
            <input type="hidden" name="action" value="<?php echo esc_attr( self::SAVE_ACTION ); ?>">
            <input type="hidden" name="profile" value="<?php echo esc_attr( $slug ); ?>">
            <?php wp_nonce_field( self::SAVE_ACTION ); ?>

            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><label for="sfaf-profile-name">Name</label></th>
                    <td><input type="text" id="sfaf-profile-name" name="name" class="regular-text" maxlength="<?php echo (int) SFAF_Chat_Profiles::MAX_NAME; ?>" value="<?php echo esc_attr( $p['name'] ); ?>" required>
                        <p class="description">For staff: on these screens and in Insights.</p></td>
                </tr>
            </table>

            <h3>Look</h3>
            <p>Colors (with the contrast check), title, logo and launcher icon, with a live preview: <?php echo $link( SFAF_Chat_Admin_Appearance::PAGE, 'Appearance for this profile' ); // phpcs:ignore -- escaped in $link ?>.</p>

            <h3>Welcome</h3>
            <p>Greeting and alerts: <?php echo $link( SFAF_Chat_Admin_Messages::PAGE, 'Welcome & Alerts for this profile' ); // phpcs:ignore ?>. Starter questions: <?php echo $link( SFAF_Chat_Admin_Questions::PAGE, 'Suggested Questions for this profile' ); // phpcs:ignore ?>.</p>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row">SFAF closures</th>
                    <td><label><input type="checkbox" name="closures" value="1" <?php checked( $p['closures'] ); ?>> Tell the chat about SFAF closures from the calendar (holidays and the like)</label></td>
                </tr>
            </table>

            <h3>Knowledge</h3>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row">Indexed sites</th>
                    <td><fieldset>
                            <legend class="screen-reader-text">Indexed sites</legend>
                            <label class="sfaf-chat-stack"><input type="radio" name="sites_mode" value="all" <?php checked( array() === $p['sites'] ); ?>> Every site</label>
                            <label class="sfaf-chat-stack"><input type="radio" name="sites_mode" value="some" <?php checked( array() !== $p['sites'] ); ?>> Only these:</label>
                            <?php foreach ( $lanes as $source => $label ) : ?>
                                <label class="sfaf-chat-stack sfaf-chat-indent"><input type="checkbox" name="sites[]" value="<?php echo esc_attr( $source ); ?>" <?php checked( in_array( $source, $p['sites'], true ) ); ?>> <?php echo esc_html( $label ); ?></label>
                            <?php endforeach; ?>
                        </fieldset>
                        <p class="description">The pages and blog posts the chat may answer from and link to. Sites are set up on the Indexing screen.</p></td>
                </tr>
                <tr>
                    <th scope="row"><label for="sfaf-profile-include">Only pages at</label></th>
                    <td><textarea id="sfaf-profile-include" name="include" rows="3" class="large-text code" placeholder="/rides/*"><?php echo esc_textarea( implode( "\n", $p['include'] ) ); ?></textarea>
                        <p class="description">Optional, one per line. Leave empty for every page of the sites above. Same patterns as Suggested Questions: <code>/x</code>, <code>/x/*</code> or a full address.</p></td>
                </tr>
                <tr>
                    <th scope="row"><label for="sfaf-profile-exclude">Never pages at</label></th>
                    <td><textarea id="sfaf-profile-exclude" name="exclude" rows="3" class="large-text code"><?php echo esc_textarea( implode( "\n", $p['exclude'] ) ); ?></textarea>
                        <p class="description">Optional, one per line.</p></td>
                </tr>
                <tr>
                    <th scope="row">SFAF knowledge base</th>
                    <td><label><input type="checkbox" name="use_kb" value="1" <?php checked( $p['use_kb'] ); ?>> Use the SFAF knowledge base (the curated core: services, hours, locations)</label></td>
                </tr>
                <tr>
                    <th scope="row"><label for="sfaf-profile-knowledge">Profile knowledge</label></th>
                    <td><textarea id="sfaf-profile-knowledge" name="knowledge" rows="6" class="large-text" maxlength="<?php echo (int) SFAF_Chat_Profiles::MAX_KNOWLEDGE; ?>"><?php echo esc_textarea( $p['knowledge'] ); ?></textarea>
                        <p class="description">Optional facts for this chat only, in plain text, such as dates or a phone number that isn't on a page. Answers use them; they have no link.</p></td>
                </tr>
            </table>

            <h3>Questions outside this profile</h3>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row">Handling</th>
                    <td><fieldset>
                            <legend class="screen-reader-text">Off-topic handling</legend>
                            <?php foreach ( SFAF_Chat_Profiles::OFF_TOPIC as $key => $label ) : ?>
                                <label class="sfaf-chat-stack"><input type="radio" name="off_topic" value="<?php echo esc_attr( $key ); ?>" <?php checked( $p['off_topic'], $key ); ?>> <?php echo esc_html( $label ); ?></label>
                            <?php endforeach; ?>
                        </fieldset>
                        <p class="description"><strong>Point to sfaf.org:</strong> a brief reply that SFAF can help, with a link to sfaf.org. <strong>Only cover this program:</strong> a brief reply that this chat covers the topic only. Neither answers from content outside the profile.</p></td>
                </tr>
                <tr>
                    <th scope="row"><label for="sfaf-profile-topic">What this chat covers</label></th>
                    <td><input type="text" id="sfaf-profile-topic" name="topic" class="large-text" maxlength="<?php echo (int) SFAF_Chat_Profiles::MAX_TOPIC; ?>" value="<?php echo esc_attr( $p['topic'] ); ?>" placeholder="Cycle to Zero, our charity bike ride">
                        <p class="description">Needed for the two choices above. The chat uses it in its replies.</p></td>
                </tr>
            </table>

            <h3>Events</h3>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row">Calendar events</th>
                    <td><fieldset>
                            <legend class="screen-reader-text">Calendar events</legend>
                            <label class="sfaf-chat-stack"><input type="radio" name="events" value="all" <?php checked( $p['events'], 'all' ); ?>> All events</label>
                            <label class="sfaf-chat-stack"><input type="radio" name="events" value="some" <?php checked( $p['events'], 'some' ); ?>> Only these categories:</label>
                            <?php if ( array() === $cats ) : ?>
                                <p class="description sfaf-chat-indent">The SFAF Calendar has no categories here.</p>
                            <?php endif; ?>
                            <?php foreach ( $cats as $id => $name ) : ?>
                                <label class="sfaf-chat-stack sfaf-chat-indent"><input type="checkbox" name="event_cats[]" value="<?php echo (int) $id; ?>" <?php checked( in_array( (int) $id, $p['event_cats'], true ) ); ?>> <?php echo esc_html( $name ); ?></label>
                            <?php endforeach; ?>
                            <label class="sfaf-chat-stack"><input type="radio" name="events" value="none" <?php checked( $p['events'], 'none' ); ?>> No events</label>
                        </fieldset></td>
                </tr>
            </table>

            <h3>Features</h3>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row">Donate</th>
                    <td><label><input type="checkbox" name="donate" value="1" <?php checked( $p['donate'] ); ?>> Show a Donate button on donation questions</label>
                        <p><label for="sfaf-profile-donate-url">Donate link</label><br>
                            <input type="url" id="sfaf-profile-donate-url" name="donate_url" class="large-text code" maxlength="<?php echo (int) SFAF_Chat_Profiles::MAX_URL; ?>" value="<?php echo esc_attr( $p['donate_url'] ); ?>" placeholder="https://"></p>
                        <p class="description">Optional. Empty uses the SFAF donate page. The chat adds its tracking tags.</p></td>
                </tr>
                <tr>
                    <th scope="row">Contact form</th>
                    <td><label><input type="checkbox" name="contact" value="1" <?php checked( $p['contact'] ); ?>> Offer "Contact our team" (also needs the Contact screen set up)</label>
                        <p><label for="sfaf-profile-team">Default team</label><br>
                            <select id="sfaf-profile-team" name="contact_team">
                                <option value="">The Contact screen's default recipients</option>
                                <?php foreach ( $teams as $t ) : ?>
                                    <option value="<?php echo esc_attr( $t ); ?>" <?php selected( $p['contact_team'], $t ); ?>><?php echo esc_html( $t ); ?></option>
                                <?php endforeach; ?>
                            </select></p>
                        <fieldset>
                            <legend class="screen-reader-text">Routing</legend>
                            <label class="sfaf-chat-stack"><input type="radio" name="contact_route" value="any" <?php checked( $p['contact_route'], 'any' ); ?>> The chat may send a message to any team, by its subject</label>
                            <label class="sfaf-chat-stack"><input type="radio" name="contact_route" value="default" <?php checked( $p['contact_route'], 'default' ); ?>> Always to the default team</label>
                        </fieldset></td>
                </tr>
                <tr>
                    <th scope="row">Appointments</th>
                    <td><label><input type="checkbox" name="appointments" value="1" <?php checked( $p['appointments'] ); ?>> Offer the appointment chooser ("Make an appointment")</label></td>
                </tr>
                <tr>
                    <th scope="row">Read aloud</th>
                    <td><label><input type="checkbox" name="read_aloud" value="1" <?php checked( $p['read_aloud'] ); ?>> Show the Read aloud button</label></td>
                </tr>
            </table>

            <h3>Allowed sites</h3>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><label for="sfaf-profile-origins">Sites</label></th>
                    <td><textarea id="sfaf-profile-origins" name="origins" rows="4" class="large-text code" placeholder="www.cycletozero.org"><?php echo esc_textarea( implode( "\n", $p['origins'] ) ); ?></textarea>
                        <p class="description">One per line, such as <code>www.cycletozero.org</code>. The chat answers only on these sites (and on this WordPress site, for testing); anywhere else it is refused. Add both the www and the bare address if the site uses both.</p></td>
                </tr>
            </table>

            <?php submit_button( 'Save profile' ); ?>
        </form>

        <h3>Embed</h3>
        <p>Put this line in the footer of every page that should show this chat:</p>
        <?php $this->embed( $slug, 'sfaf-embed-edit' ); ?>
        <p class="description">A script tag with a short name that doesn't exist loads the Default profile.</p>

        <h3>Prompt cache</h3>
        <p class="description"><?php echo esc_html( $cache ); ?> Saving this profile starts its cache again.</p>
        <?php
    }
}
