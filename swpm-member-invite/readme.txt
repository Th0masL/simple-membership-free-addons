=== Simple Membership Member Invite ===
Contributors: smp7, wp.insider
Donate link: https://simple-membership-plugin.com/
Tags: membership, invitation, invite, registration
Requires at least: 6.0
Tested up to: 7.1
Stable tag: 1.0
License: GPLv2 or later

Simple Membership Addon to invite people by email to a membership level, without a payment.

== Description ==

This addon adds a "Invite Members" menu to Simple Membership. Enter an email address (and optionally a first and last name), choose a membership level, and click "Send the Invitation". Useful to give free access to a paid membership level to a few people (family, friends, partners, reviewers).

The invited person receives an email with a unique link. The link opens the registration page of Simple Membership, where the person chooses a username and a password. The membership level comes from the invitation and cannot be changed by the person. This is the same registration completion process as the one used after a payment, so the registration form, its checks (CAPTCHA, terms and conditions) and the emails sent after the registration work as usual.

The "Invite Members" page lists the invitations that were not used yet. For each one you can:

* send the email again ("Resend"),
* copy the registration link and send it yourself (for example in a chat message),
* cancel the invitation ("Cancel"): its link no longer works.

The account always gets the invited email address: the email field of the registration form is read-only, and the address is also set on the server (a changed address is ignored). A link works for one account only: opening it does not use it, completing the registration does. An email address that already belongs to a member, or to an existing WordPress user, cannot be invited.

The text of the invitation email can be changed in Simple Membership > Settings > Addons Settings. It must contain the {reg_link} merge tag (the unique link). You can also use {site_name} and the usual email merge tags of Simple Membership ({first_name}, {last_name}, {email}, {membership_level_name}...).

Until the person completes the registration, the invitation is a member record without a username (account status "inactive"). It appears in the members list like the members who paid and did not complete their registration yet.

= Translations =

The addon is in English, with a French translation (languages/swpm-member-invite-fr_FR.po). To add a language, translate languages/swpm-member-invite.pot (for example with Poedit) and save the .po and .mo files as languages/swpm-member-invite-{locale}.po/.mo. The invitation email is written in the site language, and the default email text is translated too (when the email fields of the settings are empty).

= For developers =

* `swpm_member_invite_created` (action): an invitation was created. Arguments: member ID, whether the email was sent.
* `swpm_member_invite_accepted` (action): an invited person completed the registration. Arguments: member ID, member data of the registration form (same as the `swpm_front_end_registration_complete_user_data` action).
* `swpm_member_invite_email_subject` and `swpm_member_invite_email_body` (filters): the invitation email. Arguments: the text, member ID.
* `swpm_member_invite_member_data` (filter): the member record data before it is saved.
* `swpm_member_invite_allow_existing_wp_user` (filter): return true to allow inviting the email address of an existing WordPress user that is not an administrator (only useful if the site links existing WordPress users with the `swpm_allow_existing_wp_user_registration` filter). Arguments: false, the WP_User.

This addon requires the [Simple Membership Plugin](https://wordpress.org/plugins/simple-membership/) version 4.9.3 or later.

== Installation ==

1. Upload `swpm-member-invite` folder to the `/wp-content/plugins/` directory
1. Activate the plugin through the 'Plugins' menu in WordPress
1. Go to WP Membership > Invite Members

== Changelog ==

= 1.0 =
- First version.
