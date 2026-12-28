<?php
declare(strict_types=1);

namespace Align\Workflow;

use Align\Health\Health;
use Align\Lifecycle\Lifecycle;
use Align\Mail\Notifications;

/**
 * 2.55.0 Every setting by name, for Search settings (the side list on the Settings pages) and Find anything (Ctrl K). Each
 * leads to its page with #find=<field>, where app.js scrolls to the field of that name (or element of that id) and marks
 * it. A field that isn't on the page just now (it can depend on what's connected) only opens the page.
 *
 * Security assumptions: fixed words and addresses, nothing from the database; callers show them to admins only, and the
 * pages check the role themselves. Labels and words are plain text: escape them.
 */
final class SettingsFind
{
    /** Settings page (a key of Menu::SETTINGS) => [field name or element id, label, other words people look for]. */
    private const FIELDS = [
        'general' => [
            ['company_name', 'Company name', 'business msp details reports'],
            ['company_phone', 'Company phone', 'telephone number'],
            ['company_emergency_phone', '24/7 security phone', 'emergency incident response number'],
            ['company_email', 'Company email', 'address contact'],
            ['company_website', 'Company website', 'url web address'],
            ['company_address', 'Company address', 'street contracts'],
            ['report_footer', 'Report footer', 'printed pdf bottom text'],
            ['source_url', 'Source code link', 'agpl license terms'],
            ['feedback-enabled', 'Let staff report bugs and request features', 'feedback button'],
            ['locale_currency', 'Currency', 'money dollar euro pound'],
            ['locale_currency_position', 'Currency symbol position', 'money before after'],
            ['locale_number', 'Number format', 'thousands decimal separator comma'],
            ['locale_date', 'Date format', 'day month year'],
            ['locale_time', 'Time format', 'clock 12 24 hour am pm'],
            ['locale_week_start', 'First day of the week', 'calendar monday sunday starts'],
            ['timezone', 'Time zone', 'timezone clock region'],
            ['session_idle_minutes', 'Sign out after inactivity', 'idle timeout session logout security'],
            ['session_max_hours', 'Sign out after a number of hours', 'session length logout security'],
            ['remember_2fa_days', 'Remember a browser', '2fa mfa two-factor code trust device days security'],
        ],
        'planning' => [
            ['fiscal_year_start', 'Budget year starts in', 'fiscal financial month'],
            ['plan_start', '3-year plan begins with', 'this next budget year roadmap'],
            ['meeting_default_minutes', 'Default meeting length', 'minutes duration'],
            ['eol_plan_months', 'Flag "plan replacement" within', 'end of life eol months warning'],
            ['warranty_warn_days', 'Flag warranty expiring within', 'days warning'],
            ['stale_days', 'Mark devices stale after', 'no check-in offline days'],
            ['warranty_recheck_days', 'Re-check vendor warranties every', 'dell lenovo lookup days'],
            ['spares_in_seats', 'Count spare devices in contract seats', 'tech closet billing'],
            ['asset-types', 'Your own asset types', 'custom device type printer camera'],
        ],
        'checks' => [
            ['health_good', 'Health score: healthy from', 'green threshold'],
            ['health_warn', 'Health score: needs attention from', 'yellow amber threshold'],
            ['sat_training_pass', 'Security training passes at', 'awareness learners completed percent'],
            ['sat_click_max', 'Phishing click rate limit', 'awareness simulation percent'],
            ['sat_campaign_months', 'Last phishing campaign within', 'awareness months'],
            ['backup_stale_hours', 'Backup overdue after', 'restore point age hours old'],
            ['sla_target', 'SLA goal', 'service level targets met percent response'],
        ],
        'os' => [['os-dates', 'Operating system support dates', 'windows macos linux end of support eos eol']],
        'notifications' => [
            ['notif_digest_hour', 'When digests are sent', 'daily summary email hour time'],
            ['notif_weekly_day', 'Day weekly emails are sent', 'digest'],
            ['notif_meeting_reminder_hours', 'Meeting reminder time', 'hours before'],
            ['mail_meeting_mode', 'How meeting invitations are sent', 'calendar ics outlook google'],
            ['mail_meeting_organizer', 'Organizer of meeting invitations', 'calendar mailbox owner'],
            ['mail_teams_links', 'Add Teams or Meet links to invitations', 'video online meeting'],
        ],
        'branding' => [
            ['brand_name', 'App name', 'product title rename'],
            ['logo_light', 'Logo for light mode', 'image upload picture'],
            ['logo', 'Logo for dark mode', 'image upload picture menu'],
            ['favicon', 'Browser icon', 'favicon tab'],
            ['brand_primary', 'Brand color', 'colour theme accent button'],
            ['brand_sidebar', 'Menu color', 'sidebar dark light colour'],
            ['brand_login_message', 'Sign-in page message', 'login text welcome'],
            ['brand_logo_only', 'Hide the app name next to the logo', 'my logo already includes our name'],
            ['bg_staff', 'Staff sign-in background', 'login page picture image'],
            ['bg_staff_dim', 'Darken the staff sign-in background', 'login page picture'],
            ['bg_portal', 'Client portal sign-in background', 'login page picture image'],
            ['bg_portal_dim', 'Darken the client portal sign-in background', 'login page picture'],
        ],
        'signin' => [
            ['sso-app', 'Sign in with Microsoft 365', 'sso single sign-on entra azure login set up'],
            ['sso-enabled', 'Staff sign in with Microsoft 365 only', 'sso turn on require entra'],
            ['sso-bg', 'Break-glass admin', 'sso emergency account breakglass'],
        ],
        'api' => [
            ['rest-api', 'Turn the API on or off', 'rest integration'],
            ['api-keys', 'API keys', 'token create revoke n8n zapier automation'],
        ],
        'system' => [
            ['sys-updates', 'Update MSP Align', 'version upgrade new release'],
            ['sys-backup', 'Download a backup', 'export database save'],
            ['backup_reminder_days', 'Remind admins to download a backup', 'days email'],
            ['key', 'Backup key', 'encryption private public age'],
            ['restore', 'Restore from a backup', 'recover import'],
        ],
        'diagnostics' => [
            ['diag-data', 'Database size and counts', 'storage'],
            ['diag-problems', 'Recent problems', 'errors log'],
            ['demo-data', 'Demo data', 'sample made up clients remove load'],
        ],
    ];

    /** Every setting: [page key, field, label, words, address]; the ones per kind of device, health area and email by their own names. */
    public static function all(): array
    {
        $out = [];
        foreach (self::FIELDS as $page => $fields) {
            foreach ($fields as [$field, $label, $words]) {
                $out[] = [$page, $field, $label, $words, Menu::SETTINGS[$page][0] . '#find=' . $field];
            }
        }
        foreach (Lifecycle::CLASSES as $class => $label) {
            $out[] = ['planning', "lifespan_$class", "Lifespan: $label", 'lifecycle policy years replace end of life', Menu::SETTINGS['planning'][0] . "#find=lifespan_$class"];
            $out[] = ['planning', "cost_$class", "Replacement cost: $label", 'lifecycle policy price budget', Menu::SETTINGS['planning'][0] . "#find=cost_$class"];
        }
        foreach (Health::PILLARS as $key => [$label]) {
            $out[] = ['checks', "health_weight_$key", "Health score weight: $label", 'client pillar', Menu::SETTINGS['checks'][0] . "#find=health_weight_$key"];
        }
        foreach (Notifications::CATALOG as $key => $n) {
            $out[] = ['notifications', "on-$key", $n[0] . ' email', 'notification alert ' . $n[1], Menu::SETTINGS['notifications'][0] . "#find=on-$key"];
        }
        return $out;
    }
}
