<?php
/*
Plugin Name: SWPM Member Invite
Plugin URI: https://simple-membership-plugin.com/
Description: Simple Membership plugin addon to invite people by email to a membership level, without a payment. The invited person gets a unique link and completes the registration (username and password), like a member who paid.
Author: wp.insider, Th0masL
Author URI: https://simple-membership-plugin.com/
Version: 1.0
Text Domain: swpm-member-invite
Domain Path: /languages
*/

// Slug for this addon: swpm_member_invite_

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) exit;

define( 'SWPM_MEMBER_INVITE_VERSION', '1.0' );

// Member meta key that marks a member record created by an invitation (Simple Membership's members meta table).
define( 'SWPM_MEMBER_INVITE_META_KEY', 'swpm_member_invite' );

add_action( 'plugins_loaded', 'swpm_member_invite_init' );
add_action( 'init', 'swpm_member_invite_load_textdomain' );

// Translations: languages/swpm-member-invite-{locale}.mo in this addon's folder (a file of the same name in
// wp-content/languages/plugins/ is used first, if there is one).
function swpm_member_invite_load_textdomain() {
	load_plugin_textdomain( 'swpm-member-invite', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
}

function swpm_member_invite_init() {
	if ( ! class_exists( 'SwpmSettings' ) || ! class_exists( 'SwpmMembersMeta' ) ) {
		return; // Simple Membership is not active (or too old).
	}

	// Admin page: WP Membership > Invite Members.
	add_action( 'swpm_after_main_admin_menu', 'swpm_member_invite_admin_menu' );

	// Email settings (Simple Membership > Settings > Addons Settings).
	add_action( 'swpm_addon_settings_section', 'swpm_member_invite_settings_ui' );
	add_action( 'swpm_addon_settings_save', 'swpm_member_invite_settings_save' );

	// The invited person completed the registration.
	add_action( 'swpm_front_end_registration_complete_user_data', 'swpm_member_invite_registration_completed' );

	// The registration form opened with an invitation link: the account always gets the invited email address.
	add_action( 'swpm_front_end_registration_form_submitted', 'swpm_member_invite_force_email_on_submit' );
	add_filter( 'swpm_registration_data_before_save', 'swpm_member_invite_force_email_before_save' );
	add_action( 'wp_footer', 'swpm_member_invite_lock_email_field' );

	// A member record is deleted: delete its invitation data too.
	add_action( 'swpm_before_user_delete_action', 'swpm_member_invite_delete_meta' );
}

function swpm_member_invite_permission() {
	return defined( 'SWPM_MANAGEMENT_PERMISSION' ) ? SWPM_MANAGEMENT_PERMISSION : 'manage_options';
}

/* -------------------------------------------------------------------------------------------------------------------
 * Settings: the invitation email.
 * ---------------------------------------------------------------------------------------------------------------- */

function swpm_member_invite_default_subject() {
	return __( '{site_name}: your account is waiting for you', 'swpm-member-invite' );
}

function swpm_member_invite_default_body() {
	return __( "Hello {first_name},\n\nYou have received an invitation to create an account on the {site_name} website.\n\nClick this link to create your account:\n{reg_link}\n\nSee you soon on {site_name}!", 'swpm-member-invite' );
}

function swpm_member_invite_get_subject() {
	$subject = SwpmSettings::get_instance()->get_value( 'swpm-addon-member-invite-mail-subject' );
	return empty( $subject ) ? swpm_member_invite_default_subject() : $subject;
}

function swpm_member_invite_get_body() {
	$body = SwpmSettings::get_instance()->get_value( 'swpm-addon-member-invite-mail-body' );
	return empty( $body ) ? swpm_member_invite_default_body() : $body;
}

function swpm_member_invite_settings_ui() {
	?>
	<h3><?php _e( 'Member Invite Addon Settings', 'swpm-member-invite' ); ?></h3>
	<table class="form-table">
		<tbody>
			<tr>
				<th scope="row"><?php _e( 'Invitation Email Subject', 'swpm-member-invite' ); ?></th>
				<td>
					<input type="text" class="large-text" name="swpm-addon-member-invite-mail-subject" value="<?php echo esc_attr( swpm_member_invite_get_subject() ); ?>" />
				</td>
			</tr>
			<tr>
				<th scope="row"><?php _e( 'Invitation Email Body', 'swpm-member-invite' ); ?></th>
				<td>
					<textarea class="large-text" rows="10" name="swpm-addon-member-invite-mail-body"><?php echo esc_textarea( swpm_member_invite_get_body() ); ?></textarea>
					<p class="description"><?php _e( 'Sent when you invite someone from the "Invite Members" menu. {reg_link} is the unique link to complete the registration (it must be in the email). You can also use {site_name}, {first_name}, {last_name}, {email}, {membership_level_name} and the other email merge tags of Simple Membership. Leave the fields empty to use the default text.', 'swpm-member-invite' ); ?></p>
				</td>
			</tr>
		</tbody>
	</table>
	<?php
}

function swpm_member_invite_settings_save() {
	$settings = SwpmSettings::get_instance();
	$subject  = isset( $_POST['swpm-addon-member-invite-mail-subject'] ) ? sanitize_text_field( wp_unslash( $_POST['swpm-addon-member-invite-mail-subject'] ) ) : '';
	$body     = isset( $_POST['swpm-addon-member-invite-mail-body'] ) ? wp_kses_post( wp_unslash( $_POST['swpm-addon-member-invite-mail-body'] ) ) : '';
	// The default text is not saved (so a translation of the default text is used).
	$settings->set_value( 'swpm-addon-member-invite-mail-subject', swpm_member_invite_default_subject() === $subject ? '' : $subject );
	$settings->set_value( 'swpm-addon-member-invite-mail-body', swpm_member_invite_normalize_newlines( swpm_member_invite_default_body() ) === swpm_member_invite_normalize_newlines( $body ) ? '' : $body );
	$settings->save();
}

function swpm_member_invite_normalize_newlines( $text ) {
	return trim( str_replace( "\r\n", "\n", $text ) );
}

/* -------------------------------------------------------------------------------------------------------------------
 * Invitations.
 * ---------------------------------------------------------------------------------------------------------------- */

/**
 * The membership levels a person can be invited to: all levels except the ones that use the WordPress "administrator"
 * role (Simple Membership refuses a registration for those levels).
 */
function swpm_member_invite_levels() {
	global $wpdb;
	$levels = array();
	$rows   = $wpdb->get_results( "SELECT id, alias, role FROM {$wpdb->prefix}swpm_membership_tbl WHERE id != 1 ORDER BY id" );
	foreach ( (array) $rows as $row ) {
		if ( 'administrator' === $row->role ) {
			continue;
		}
		$levels[ (int) $row->id ] = $row->alias;
	}
	return $levels;
}

/**
 * The registration completion link of a member record (the same link a member gets after a payment).
 */
function swpm_member_invite_link( $member ) {
	$url = SwpmSettings::get_instance()->get_value( 'registration-page-url' );
	if ( empty( $url ) || empty( $member->reg_code ) ) {
		return '';
	}
	return add_query_arg(
		array(
			'member_id' => $member->member_id,
			'code'      => $member->reg_code,
		),
		$url
	);
}

/**
 * Returns the invitation data of a member record, or false when the record was not created by an invitation.
 */
function swpm_member_invite_get_meta( $member_id ) {
	$invite = SwpmMembersMeta::get( $member_id, SWPM_MEMBER_INVITE_META_KEY, true );
	return is_array( $invite ) ? $invite : false;
}

/**
 * Returns the member record of an invitation that was not used yet, or null.
 */
function swpm_member_invite_get_pending( $member_id ) {
	$member = SwpmMemberUtils::get_user_by_id( $member_id );
	if ( empty( $member ) || ! empty( $member->user_name ) || empty( $member->reg_code ) || ! swpm_member_invite_get_meta( $member_id ) ) {
		return null;
	}
	return $member;
}

/**
 * The invitations that were not used yet, newest first.
 */
function swpm_member_invite_get_all_pending() {
	global $wpdb;
	return $wpdb->get_results(
		$wpdb->prepare(
			"SELECT m.*, mm.meta_value AS invite_meta FROM {$wpdb->prefix}swpm_members_tbl m
			INNER JOIN {$wpdb->prefix}swpm_members_meta_tbl mm ON mm.member_id = m.member_id AND mm.meta_key = %s
			WHERE ( m.user_name = '' OR m.user_name IS NULL ) AND m.reg_code != ''
			ORDER BY m.member_id DESC",
			SWPM_MEMBER_INVITE_META_KEY
		)
	);
}

/**
 * Creates an invitation: a member record without username and password, with a registration code (like the record
 * Simple Membership creates after a payment), then sends the invitation email.
 *
 * Returns an array: 'succeeded' (bool), 'message' (string), 'member_id' (int, when the record was created).
 */
function swpm_member_invite_create( $email, $first_name, $last_name, $level_id ) {
	global $wpdb;

	if ( ! is_email( $email ) ) {
		return array( 'succeeded' => false, 'message' => __( 'Please enter a valid email address.', 'swpm-member-invite' ) );
	}
	$levels = swpm_member_invite_levels();
	if ( ! isset( $levels[ $level_id ] ) ) {
		return array( 'succeeded' => false, 'message' => __( 'Please select a membership level.', 'swpm-member-invite' ) );
	}
	if ( empty( SwpmSettings::get_instance()->get_value( 'registration-page-url' ) ) ) {
		return array( 'succeeded' => false, 'message' => __( 'The registration page URL is not set (Simple Membership > Settings > General Settings > Pages Settings).', 'swpm-member-invite' ) );
	}

	// The email address must not belong to a member yet.
	$existing = SwpmMemberUtils::get_user_by_email( $email );
	if ( $existing ) {
		if ( empty( $existing->user_name ) && swpm_member_invite_get_meta( $existing->member_id ) ) {
			$message = __( 'An invitation was already sent to this email address and is not used yet. You can send it again with the "Resend" button below.', 'swpm-member-invite' );
		} elseif ( empty( $existing->user_name ) ) {
			/* translators: %d: member ID. */
			$message = sprintf( __( 'This email address belongs to a member who has not completed the registration yet (member ID: %d).', 'swpm-member-invite' ), $existing->member_id );
		} else {
			/* translators: %d: member ID. */
			$message = sprintf( __( 'This email address already belongs to a member (member ID: %d). To give this member access to another membership level, edit the member.', 'swpm-member-invite' ), $existing->member_id );
		}
		return array( 'succeeded' => false, 'message' => $message );
	}

	// An existing WordPress user with this email address: Simple Membership refuses the registration (unless the site
	// links existing WordPress users with the "swpm_allow_existing_wp_user_registration" filter). An administrator never.
	$wp_user = get_user_by( 'email', $email );
	if ( $wp_user ) {
		$is_admin = in_array( 'administrator', (array) $wp_user->roles, true ) || is_super_admin( $wp_user->ID );
		if ( $is_admin || ! apply_filters( 'swpm_member_invite_allow_existing_wp_user', false, $wp_user ) ) {
			/* translators: %s: WordPress username. */
			return array( 'succeeded' => false, 'message' => sprintf( __( 'This email address belongs to an existing WordPress user (%s). The registration would be refused.', 'swpm-member-invite' ), $wp_user->user_login ) );
		}
	}

	$now  = SwpmUtils::get_current_date_in_wp_zone();
	$data = array(
		'user_name'           => '',
		'password'            => '',
		'first_name'          => $first_name,
		'last_name'           => $last_name,
		'email'               => $email,
		'membership_level'    => $level_id,
		'gender'              => 'not specified',
		'member_since'        => $now,
		'subscription_starts' => $now,
		'last_accessed'       => $now,
		// Replaced when the registration is completed (the account status of the level or of the settings). Not
		// "pending": Simple Membership can delete pending accounts automatically.
		'account_state'       => 'inactive',
		// Random registration code, same format as the one created after a payment.
		'reg_code'            => bin2hex( random_bytes( 16 ) ),
	);
	$data = apply_filters( 'swpm_member_invite_member_data', $data );
	$wpdb->insert( "{$wpdb->prefix}swpm_members_tbl", array_filter( $data, 'is_scalar' ) );
	$member_id = (int) $wpdb->insert_id;
	if ( empty( $member_id ) ) {
		SwpmLog::log_simple_debug( 'Member Invite addon: could not create the member record for ' . $email . '.', false );
		return array( 'succeeded' => false, 'message' => __( 'Could not create the member record. Enable the debug log file then try again to get more details.', 'swpm-member-invite' ) );
	}

	SwpmMembersMeta::add(
		$member_id,
		SWPM_MEMBER_INVITE_META_KEY,
		array(
			'invited_at' => current_time( 'mysql' ),
			'invited_by' => get_current_user_id(),
			'sent_count' => 0,
			'last_sent'  => '',
		)
	);
	SwpmLog::log_simple_debug( 'Member Invite addon: invitation created for ' . $email . ' (member ID: ' . $member_id . ', membership level ID: ' . $level_id . ').', true );

	$sent = swpm_member_invite_send_email( $member_id );

	/**
	 * An invitation was created.
	 *
	 * @param int  $member_id Member ID of the invitation (the record has no username yet).
	 * @param bool $sent      Whether the invitation email was sent.
	 */
	do_action( 'swpm_member_invite_created', $member_id, $sent );

	if ( ! $sent ) {
		return array(
			'succeeded' => false,
			'member_id' => $member_id,
			/* translators: %s: email address. */
			'message'   => sprintf( __( 'The invitation for %s was created, but the email could not be sent. Try again with the "Resend" button, or copy the registration link below and send it yourself.', 'swpm-member-invite' ), $email ),
		);
	}
	return array(
		'succeeded' => true,
		'member_id' => $member_id,
		/* translators: %s: email address. */
		'message'   => sprintf( __( 'Invitation sent to %s.', 'swpm-member-invite' ), $email ),
	);
}

/**
 * Sends (or sends again) the invitation email of a pending invitation. Returns true when the email was sent.
 */
function swpm_member_invite_send_email( $member_id ) {
	$member = swpm_member_invite_get_pending( $member_id );
	if ( empty( $member ) ) {
		return false;
	}
	$link = swpm_member_invite_link( $member );
	if ( empty( $link ) ) {
		return false;
	}

	// The email is written in the site language (the admin who sends it may use another language in the dashboard).
	$switched = switch_to_locale( get_locale() );

	$settings  = SwpmSettings::get_instance();
	$site_name = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
	$subject   = str_replace( '{site_name}', $site_name, swpm_member_invite_get_subject() );
	$body      = str_replace( '{site_name}', $site_name, html_entity_decode( swpm_member_invite_get_body() ) );
	if ( '' === trim( (string) $member->first_name ) ) {
		// No first name: "Hello {first_name}," becomes "Hello,".
		$subject = str_replace( ' {first_name}', '', $subject );
		$body    = str_replace( ' {first_name}', '', $body );
	}
	$args      = array( 'reg_link' => $link );
	$subject   = SwpmMiscUtils::replace_dynamic_tags( $subject, $member_id, $args );
	$body      = SwpmMiscUtils::replace_dynamic_tags( $body, $member_id, $args );

	$subject = apply_filters( 'swpm_member_invite_email_subject', $subject, $member_id );
	$body    = apply_filters( 'swpm_member_invite_email_body', $body, $member_id );
	if ( $switched ) {
		restore_previous_locale();
	}

	$from    = $settings->get_value( 'email-from' );
	$headers = empty( $from ) ? '' : 'From: ' . $from . "\r\n";

	// SwpmMiscUtils::mail() does not return the result of wp_mail(): watch for a failure.
	$failed  = false;
	$watcher = function () use ( &$failed ) {
		$failed = true;
	};
	add_action( 'wp_mail_failed', $watcher );
	SwpmMiscUtils::mail( $member->email, $subject, $body, $headers );
	remove_action( 'wp_mail_failed', $watcher );

	if ( $failed ) {
		SwpmLog::log_simple_debug( 'Member Invite addon: the invitation email to ' . $member->email . ' could not be sent.', false );
		return false;
	}

	$invite               = swpm_member_invite_get_meta( $member_id );
	$invite['sent_count'] = (int) ( isset( $invite['sent_count'] ) ? $invite['sent_count'] : 0 ) + 1;
	$invite['last_sent']  = current_time( 'mysql' );
	SwpmMembersMeta::update( $member_id, SWPM_MEMBER_INVITE_META_KEY, $invite );
	SwpmLog::log_simple_debug( 'Member Invite addon: invitation email sent to ' . $member->email . '.', true );
	return true;
}

/**
 * Cancels a pending invitation: deletes its member record (it has no username, so there is no WordPress user).
 */
function swpm_member_invite_cancel( $member_id ) {
	global $wpdb;
	$member = swpm_member_invite_get_pending( $member_id );
	if ( empty( $member ) ) {
		return false;
	}
	do_action( 'swpm_before_user_delete_action', $member_id ); // Also deletes the invitation data (see below).
	$deleted = $wpdb->delete(
		"{$wpdb->prefix}swpm_members_tbl",
		array( 'member_id' => $member_id ),
		array( '%d' )
	);
	SwpmMembersMeta::delete( $member_id, SWPM_MEMBER_INVITE_META_KEY );
	SwpmLog::log_simple_debug( 'Member Invite addon: invitation for ' . $member->email . ' cancelled (member ID: ' . $member_id . ').', true );
	return (bool) $deleted;
}

function swpm_member_invite_delete_meta( $member_id ) {
	SwpmMembersMeta::delete( absint( $member_id ), SWPM_MEMBER_INVITE_META_KEY );
}

/**
 * Returns the pending invitation of the registration completion link in the current URL (member_id and code), or null.
 */
function swpm_member_invite_from_request() {
	if ( ! SwpmUtils::is_paid_registration() ) {
		return null;
	}
	$member = SwpmUtils::get_paid_member_info(); // Checks the member ID and the code together.
	if ( empty( $member ) ) {
		return null;
	}
	return swpm_member_invite_get_pending( $member->member_id );
}

/**
 * The invitation is for one email address: whatever the form sends, the account gets the invited email address.
 * Runs before the form is checked, so the checks (email already used...) are done with the invited address.
 */
function swpm_member_invite_force_email_on_submit() {
	$invite = swpm_member_invite_from_request();
	if ( $invite ) {
		$_POST['email'] = $invite->email;
	}
}

// Second safety net, just before the member record is saved.
function swpm_member_invite_force_email_before_save( $member_info ) {
	$invite = swpm_member_invite_from_request();
	if ( $invite && is_array( $member_info ) ) {
		$member_info['email'] = $invite->email;
	}
	return $member_info;
}

/**
 * Shows the email field of the registration form as read-only when it is opened with an invitation link (the address
 * cannot be changed anyway, see above).
 */
function swpm_member_invite_lock_email_field() {
	if ( ! swpm_member_invite_from_request() ) {
		return;
	}
	?>
	<script>
	( function () {
		var field = document.querySelector( '.swpm-registration-widget-form input[name="email"], #swpm-registration-form input[name="email"], form input#email[name="email"]' );
		if ( field ) {
			field.readOnly = true;
			field.setAttribute( 'aria-readonly', 'true' );
			field.style.backgroundColor = '#f0f0f0';
			field.style.cursor = 'not-allowed';
		}
	} )();
	</script>
	<?php
}

/**
 * The invited person completed the registration (from the registration completion link).
 */
function swpm_member_invite_registration_completed( $member_info ) {
	if ( ! SwpmUtils::is_paid_registration() ) {
		return;
	}
	$member_id = absint( filter_input( INPUT_GET, 'member_id', FILTER_SANITIZE_NUMBER_INT ) );
	$invite    = $member_id ? swpm_member_invite_get_meta( $member_id ) : false;
	if ( empty( $invite ) || ! empty( $invite['accepted_at'] ) ) {
		return;
	}
	$member = SwpmMemberUtils::get_user_by_id( $member_id );
	if ( empty( $member ) || empty( $member->user_name ) ) {
		return;
	}
	$invite['accepted_at'] = current_time( 'mysql' );
	SwpmMembersMeta::update( $member_id, SWPM_MEMBER_INVITE_META_KEY, $invite );
	SwpmLog::log_simple_debug( 'Member Invite addon: invitation accepted by member ID ' . $member_id . '.', true );

	/**
	 * An invited person completed the registration.
	 *
	 * @param int   $member_id   Member ID.
	 * @param array $member_info Member data of the registration form (as in "swpm_front_end_registration_complete_user_data").
	 */
	do_action( 'swpm_member_invite_accepted', $member_id, $member_info );
}

/* -------------------------------------------------------------------------------------------------------------------
 * Admin page.
 * ---------------------------------------------------------------------------------------------------------------- */

function swpm_member_invite_admin_menu( $menu_parent_slug ) {
	add_submenu_page( $menu_parent_slug, __( 'Invite Members', 'swpm-member-invite' ), __( 'Invite Members', 'swpm-member-invite' ), swpm_member_invite_permission(), 'swpm-member-invite', 'swpm_member_invite_admin_page' );
}

/**
 * Handles the forms of the admin page. Returns the notice to show (array 'succeeded', 'message'), or null.
 */
function swpm_member_invite_handle_post( &$form ) {
	if ( empty( $_POST['swpm_member_invite_action'] ) ) {
		return null;
	}
	check_admin_referer( 'swpm_member_invite_action', 'swpm_member_invite_nonce' );
	if ( ! current_user_can( swpm_member_invite_permission() ) ) {
		wp_die( esc_html__( 'You do not have permission to perform this action.', 'swpm-member-invite' ) );
	}

	$action    = sanitize_key( wp_unslash( $_POST['swpm_member_invite_action'] ) );
	$member_id = isset( $_POST['member_id'] ) ? absint( $_POST['member_id'] ) : 0;

	switch ( $action ) {
		case 'invite':
			foreach ( array( 'email', 'first_name', 'last_name' ) as $field ) {
				$form[ $field ] = isset( $_POST[ $field ] ) ? sanitize_text_field( wp_unslash( $_POST[ $field ] ) ) : '';
			}
			$form['email']            = sanitize_email( $form['email'] );
			$form['membership_level'] = isset( $_POST['membership_level'] ) ? absint( $_POST['membership_level'] ) : 0;
			$result                   = swpm_member_invite_create( $form['email'], $form['first_name'], $form['last_name'], $form['membership_level'] );
			if ( ! empty( $result['member_id'] ) ) {
				// The invitation was created: empty the form (keep the level, to invite several people to the same level).
				$form['email'] = $form['first_name'] = $form['last_name'] = '';
			}
			return $result;

		case 'resend':
			$member = swpm_member_invite_get_pending( $member_id );
			if ( empty( $member ) ) {
				return array( 'succeeded' => false, 'message' => __( 'This invitation does not exist or was already used.', 'swpm-member-invite' ) );
			}
			if ( ! swpm_member_invite_send_email( $member_id ) ) {
				/* translators: %s: email address. */
				return array( 'succeeded' => false, 'message' => sprintf( __( 'The email to %s could not be sent. You can copy the registration link below and send it yourself.', 'swpm-member-invite' ), $member->email ) );
			}
			/* translators: %s: email address. */
			return array( 'succeeded' => true, 'message' => sprintf( __( 'Invitation sent again to %s.', 'swpm-member-invite' ), $member->email ) );

		case 'cancel':
			$member = swpm_member_invite_get_pending( $member_id );
			if ( empty( $member ) || ! swpm_member_invite_cancel( $member_id ) ) {
				return array( 'succeeded' => false, 'message' => __( 'This invitation does not exist or was already used.', 'swpm-member-invite' ) );
			}
			/* translators: %s: email address. */
			return array( 'succeeded' => true, 'message' => sprintf( __( 'Invitation for %s cancelled. Its link no longer works.', 'swpm-member-invite' ), $member->email ) );
	}
	return null;
}

function swpm_member_invite_format_date( $mysql_date ) {
	if ( empty( $mysql_date ) ) {
		return '—';
	}
	return mysql2date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $mysql_date );
}

function swpm_member_invite_admin_page() {
	if ( ! current_user_can( swpm_member_invite_permission() ) ) {
		wp_die( esc_html__( 'You do not have permission to perform this action.', 'swpm-member-invite' ) );
	}
	$levels = swpm_member_invite_levels();
	$form   = array(
		'email'            => '',
		'first_name'       => '',
		'last_name'        => '',
		'membership_level' => 0,
	);
	$notice = swpm_member_invite_handle_post( $form );
	?>
	<div class="wrap">
		<h1><?php esc_html_e( 'Invite Members', 'swpm-member-invite' ); ?></h1>

		<?php if ( $notice ) : ?>
			<div class="notice <?php echo $notice['succeeded'] ? 'notice-success' : 'notice-error'; ?> is-dismissible"><p><?php echo esc_html( $notice['message'] ); ?></p></div>
		<?php endif; ?>

		<p><?php esc_html_e( 'Invite someone to a membership level without a payment. The person receives an email with a unique link and creates their account (username and password) with it. The membership level is set by the invitation.', 'swpm-member-invite' ); ?></p>
		<p>
			<?php
			printf(
				/* translators: %s: link to the settings page. */
				esc_html__( 'You can change the text of the invitation email in %s.', 'swpm-member-invite' ),
				'<a href="' . esc_url( admin_url( 'admin.php?page=simple_wp_membership_settings&tab=7' ) ) . '">' . esc_html__( 'Settings > Addons Settings', 'swpm-member-invite' ) . '</a>'
			);
			?>
		</p>

		<h2><?php esc_html_e( 'Send an Invitation', 'swpm-member-invite' ); ?></h2>
		<?php if ( empty( $levels ) ) : ?>
			<p><?php esc_html_e( 'Create a membership level first.', 'swpm-member-invite' ); ?></p>
		<?php else : ?>
			<form method="post">
				<?php wp_nonce_field( 'swpm_member_invite_action', 'swpm_member_invite_nonce' ); ?>
				<input type="hidden" name="swpm_member_invite_action" value="invite" />
				<table class="form-table" role="presentation">
					<tbody>
						<tr>
							<th scope="row"><label for="swpm-member-invite-email"><?php esc_html_e( 'Email', 'swpm-member-invite' ); ?></label></th>
							<td><input type="email" id="swpm-member-invite-email" name="email" class="regular-text" required value="<?php echo esc_attr( $form['email'] ); ?>" /></td>
						</tr>
						<tr>
							<th scope="row"><label for="swpm-member-invite-first-name"><?php esc_html_e( 'First Name', 'swpm-member-invite' ); ?></label></th>
							<td><input type="text" id="swpm-member-invite-first-name" name="first_name" class="regular-text" value="<?php echo esc_attr( $form['first_name'] ); ?>" />
							<p class="description"><?php esc_html_e( 'Optional. Used in the email ({first_name}) and to fill in the registration form.', 'swpm-member-invite' ); ?></p></td>
						</tr>
						<tr>
							<th scope="row"><label for="swpm-member-invite-last-name"><?php esc_html_e( 'Last Name', 'swpm-member-invite' ); ?></label></th>
							<td><input type="text" id="swpm-member-invite-last-name" name="last_name" class="regular-text" value="<?php echo esc_attr( $form['last_name'] ); ?>" />
							<p class="description"><?php esc_html_e( 'Optional.', 'swpm-member-invite' ); ?></p></td>
						</tr>
						<tr>
							<th scope="row"><label for="swpm-member-invite-level"><?php esc_html_e( 'Membership Level', 'swpm-member-invite' ); ?></label></th>
							<td>
								<select id="swpm-member-invite-level" name="membership_level" required>
									<option value=""><?php esc_html_e( 'Select a level', 'swpm-member-invite' ); ?></option>
									<?php foreach ( $levels as $id => $alias ) : ?>
										<option value="<?php echo esc_attr( $id ); ?>" <?php selected( $form['membership_level'], $id ); ?>><?php echo esc_html( $alias . ' (' . $id . ')' ); ?></option>
									<?php endforeach; ?>
								</select>
							</td>
						</tr>
					</tbody>
				</table>
				<?php submit_button( __( 'Send the Invitation', 'swpm-member-invite' ) ); ?>
			</form>
		<?php endif; ?>

		<h2><?php esc_html_e( 'Invitations Not Used Yet', 'swpm-member-invite' ); ?></h2>
		<?php
		$pending = swpm_member_invite_get_all_pending();
		if ( empty( $pending ) ) :
			?>
			<p><?php esc_html_e( 'No invitation is waiting.', 'swpm-member-invite' ); ?></p>
		<?php else : ?>
			<p class="description"><?php esc_html_e( 'When the person creates their account, the invitation leaves this list and the person appears in the members list. You can also send the registration link yourself (it works for one account only).', 'swpm-member-invite' ); ?></p>
			<table class="widefat striped">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Email', 'swpm-member-invite' ); ?></th>
						<th><?php esc_html_e( 'Name', 'swpm-member-invite' ); ?></th>
						<th><?php esc_html_e( 'Membership Level', 'swpm-member-invite' ); ?></th>
						<th><?php esc_html_e( 'Invited', 'swpm-member-invite' ); ?></th>
						<th><?php esc_html_e( 'Last Email Sent', 'swpm-member-invite' ); ?></th>
						<th><?php esc_html_e( 'Registration Link', 'swpm-member-invite' ); ?></th>
						<th><?php esc_html_e( 'Actions', 'swpm-member-invite' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php
					foreach ( $pending as $member ) :
						$invite = maybe_unserialize( $member->invite_meta );
						$invite = is_array( $invite ) ? $invite : array();
						$level  = isset( $levels[ (int) $member->membership_level ] ) ? $levels[ (int) $member->membership_level ] : SwpmMembershipLevelUtils::get_membership_level_name_by_level_id( $member->membership_level );
						?>
						<tr>
							<td><?php echo esc_html( $member->email ); ?></td>
							<td><?php echo esc_html( trim( $member->first_name . ' ' . $member->last_name ) ); ?></td>
							<td><?php echo esc_html( $level ); ?></td>
							<td><?php echo esc_html( swpm_member_invite_format_date( isset( $invite['invited_at'] ) ? $invite['invited_at'] : '' ) ); ?></td>
							<td><?php echo esc_html( swpm_member_invite_format_date( isset( $invite['last_sent'] ) ? $invite['last_sent'] : '' ) ); ?></td>
							<td><input type="text" class="regular-text" readonly onfocus="this.select();" value="<?php echo esc_attr( swpm_member_invite_link( $member ) ); ?>" /></td>
							<td style="white-space:nowrap">
								<form method="post" style="display:inline">
									<?php wp_nonce_field( 'swpm_member_invite_action', 'swpm_member_invite_nonce' ); ?>
									<input type="hidden" name="swpm_member_invite_action" value="resend" />
									<input type="hidden" name="member_id" value="<?php echo esc_attr( $member->member_id ); ?>" />
									<?php submit_button( __( 'Resend', 'swpm-member-invite' ), 'secondary small', 'submit', false ); ?>
								</form>
								<form method="post" style="display:inline" onsubmit="return confirm('<?php echo esc_js( __( 'Cancel this invitation? Its link will no longer work.', 'swpm-member-invite' ) ); ?>');">
									<?php wp_nonce_field( 'swpm_member_invite_action', 'swpm_member_invite_nonce' ); ?>
									<input type="hidden" name="swpm_member_invite_action" value="cancel" />
									<input type="hidden" name="member_id" value="<?php echo esc_attr( $member->member_id ); ?>" />
									<?php submit_button( __( 'Cancel', 'swpm-member-invite' ), 'delete small', 'submit', false ); ?>
								</form>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
	</div>
	<?php
}
