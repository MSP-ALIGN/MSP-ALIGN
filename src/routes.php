<?php
declare(strict_types=1);

use Align\Controllers\AccountController;
use Align\Controllers\AuditController;
use Align\Controllers\AuthController;
use Align\Controllers\BrandingController;
use Align\Controllers\ClientController;
use Align\Controllers\ComplianceController;
use Align\Controllers\DashboardController;
use Align\Controllers\DeviceController;
use Align\Controllers\DocumentController;
use Align\Controllers\MappingController;
use Align\Controllers\MeetingController;
use Align\Controllers\PortalAdminController;
use Align\Controllers\PortalClosetController;
use Align\Controllers\PortalSupportController;
use Align\Controllers\PortalController;
use Align\Controllers\ReportController;
use Align\Controllers\RoadmapController;
use Align\Controllers\SettingsController;
use Align\Controllers\SyncController;
use Align\Controllers\UserController;
use Align\Router;

/*
 * Every route of the web app (the REST API has its own, in src/Api). Returns the Router for public/index.php.
 *
 * Security assumptions (reviewed route by route for 2.2.1):
 * - The Router checks the CSRF token on every POST. It checks nothing else: each handler's first line is its role
 *   check, Auth::require() (any staff, viewers included), Auth::requireRole('tech'|'admin') or
 *   PortalAuth::require(permission). A new route must do the same; core_db_e2e.py fails for a controller route
 *   that doesn't (closure routes aren't covered by that check).
 * - Paths under /portal use the portal session cookie, every other path the staff one (public/index.php), so a
 *   portal session can never reach a staff route or the reverse.
 * - Public on purpose (no sign-in): sign-in, 2FA, (2.43.0) Microsoft sign-in and its callback, sign-out, session ping (answers 401 when signed out), the old
 *   /settings/email bookmarks (fixed redirects), terms and licenses, the brand logo and sign-in backgrounds, and the
 *   portal's sign-in, reset and terms pages.
 * - Public but secret-link only (each handler looks up a random token by its hash: 256-bit, or 192-bit for calendar
 *   feeds made before 1.45): /ics/{token} (calendar feed),
 *   /portal/invite/{token}, /portal/welcome/{token}/... (onboarding), /portal/sign/{token}/... (contracts) and
 *   (2.34.0) /portal/docsign/{token}/... (documents sent for signature) and /portal/docack/{token}/... (acknowledgments).
 * - A literal route must come before a {placeholder} route that could match the same path; {id} is digits only,
 *   so "/clients/bulk" never reaches "/clients/{id}".
 */
$r = new Router();

$r->get('/login', [AuthController::class, 'loginForm']);
$r->post('/login', [AuthController::class, 'login']);
$r->get('/login/2fa', [AuthController::class, 'twoFactorForm']);
$r->post('/login/2fa', [AuthController::class, 'twoFactor']);
$r->post('/logout', [AuthController::class, 'logout']);
$r->get('/login/microsoft', [AuthController::class, 'microsoft']); // 2.43.0 Sign in with Microsoft 365 (public: it's how staff sign in)
$r->get('/login/microsoft/callback', [AuthController::class, 'microsoftCallback']);
$r->get('/session/ping', [AuthController::class, 'ping']);

$r->get('/', [DashboardController::class, 'index']);
$r->post('/dashboard/layout', [DashboardController::class, 'saveLayout']);

// Clients
$r->get('/clients', [ClientController::class, 'index']);
$r->post('/clients', [ClientController::class, 'create']);
$r->get('/clients/import', [\Align\Controllers\ImportController::class, 'index']);
$r->post('/clients/import', [\Align\Controllers\ImportController::class, 'preview']);
$r->post('/clients/import/run', [\Align\Controllers\ImportController::class, 'run']);
$r->get('/clients/import/template/{kind:str}', [\Align\Controllers\ImportController::class, 'template']);
$r->get('/clients/{id}', [ClientController::class, 'show']);
$r->post('/clients/{id}', [ClientController::class, 'update']);
$r->post('/clients/bulk', [ClientController::class, 'bulk']);
$r->post('/clients/{id}/planning', [ClientController::class, 'planning']);
$r->post('/clients/{id}/delete', [ClientController::class, 'delete']);
$r->get('/projects', [\Align\Controllers\ProjectController::class, 'index']);
$r->post('/projects', [RoadmapController::class, 'createGlobal']);
$r->get('/clients/{id}/logo', [ClientController::class, 'logo']);
$r->get('/clients/{id}/licenses', [\Align\Controllers\LicenseController::class, 'clientIndex']);
$r->post('/clients/{id}/licenses', [\Align\Controllers\LicenseController::class, 'create']);
$r->get('/licenses', [\Align\Controllers\LicenseController::class, 'index']);
// 2.8.0 vendors: each client's, and the shared templates
$r->get('/clients/{id}/vendors', [\Align\Controllers\VendorController::class, 'client']);
$r->post('/clients/{id}/vendors', [\Align\Controllers\VendorController::class, 'create']);
$r->post('/clients/{id}/domains/check', [\Align\Controllers\VendorController::class, 'checkDomains']); // 2.10.0
$r->get('/vendors', [\Align\Controllers\VendorController::class, 'index']);
// 2.29.0 AI document reading on a client's Licensing and Vendors pages
$r->get('/clients/{id}/ai-documents', [\Align\Controllers\AiDocumentController::class, 'index']);
$r->post('/clients/{id}/ai-documents', [\Align\Controllers\AiDocumentController::class, 'upload']);
$r->get('/clients/{id}/ai-documents/{doc}', [\Align\Controllers\AiDocumentController::class, 'show']);
$r->post('/clients/{id}/ai-documents/{doc}', [\Align\Controllers\AiDocumentController::class, 'update']);
// 2.30.0 AI compliance review: the client's documents checked against its frameworks (the step URL is called by the review page)
$J = \Align\Controllers\AiJobController::class; // 2.59.0 AI work in the background
$r->get('/ai/jobs', [$J, 'index']);
$r->get('/ai/jobs/summary', [$J, 'summary']);
$r->get('/ai/jobs/{id}', [$J, 'show']);
$r->post('/ai/jobs/{id}', [$J, 'update']);
$r->get('/ai/jobs/{id}/status', [$J, 'status']);
$r->get('/clients/{id}/ai-reviews', [\Align\Controllers\AiReviewController::class, 'index']);
$r->post('/clients/{id}/ai-reviews', [\Align\Controllers\AiReviewController::class, 'start']);
$r->get('/clients/{id}/ai-reviews/{rid}', [\Align\Controllers\AiReviewController::class, 'show']);
$r->post('/clients/{id}/ai-reviews/{rid}', [\Align\Controllers\AiReviewController::class, 'update']);
$r->post('/clients/{id}/ai-reviews/{rid}/fix', [\Align\Controllers\AiReviewController::class, 'fix']); // 2.59.0
$r->post('/clients/{id}/ai-reviews/recheck', [\Align\Controllers\AiReviewController::class, 'recheck']);
$r->post('/clients/{id}/ai-reviews/{rid}/step', [\Align\Controllers\AiReviewController::class, 'step']);
// 2.30.0 AI drafting: a template drafted from a review's facts; a client document updated (always as a new draft)
$r->post('/clients/{id}/ai-reviews/{rid}/draft', [\Align\Controllers\AiDraftController::class, 'fromReview']);
$r->get('/clients/{id}/ai-drafts/{did}', [\Align\Controllers\AiDraftController::class, 'form']);
$r->post('/clients/{id}/ai-drafts/{did}', [\Align\Controllers\AiDraftController::class, 'update']);
$r->post('/clients/{id}/ai-drafts/template/{tid}', [\Align\Controllers\AiDraftController::class, 'fromTemplate']); // 2.38.1 related-documents checklist
// 2.31.0 the QBR executive summary (written with AI or by hand; the staff QBR pack prints it, never the portal's)
$r->get('/clients/{id}/qbr-summary', [\Align\Controllers\AiMeetingController::class, 'summary']);
$r->post('/clients/{id}/qbr-summary', [\Align\Controllers\AiMeetingController::class, 'summarySave']);
$r->post('/clients/{id}/qbr-summary/ai', [\Align\Controllers\AiMeetingController::class, 'summaryWrite']);
$r->post('/vendors/templates', [\Align\Controllers\VendorController::class, 'templateCreate']);
$r->post('/vendors/templates/{id}', [\Align\Controllers\VendorController::class, 'templateUpdate']);
$r->get('/vendors/templates/{id}/form', [\Align\Controllers\FormController::class, 'vendorTemplate']);
$r->post('/vendors/{id}', [\Align\Controllers\VendorController::class, 'update']);
$r->get('/vendors/{id}/form', [\Align\Controllers\FormController::class, 'vendor']);
$r->get('/budget', [\Align\Controllers\BudgetController::class, 'index']);
$r->get('/renewals', [\Align\Controllers\LicenseController::class, 'renewals']);
$r->get('/help', [\Align\Controllers\HelpController::class, 'show']);
$r->get('/admin', [\Align\Controllers\AdminController::class, 'index']); // 2.35.0 the Administration area's overview
// 2.27.0 Feedback: bug reports and feature requests from the top bar
$r->get('/feedback', [\Align\Controllers\FeedbackController::class, 'index']);
$r->post('/feedback', [\Align\Controllers\FeedbackController::class, 'create']);
$r->get('/feedback/{id}', [\Align\Controllers\FeedbackController::class, 'show']);
$r->get('/feedback/{id}/screenshot', [\Align\Controllers\FeedbackController::class, 'file']);
$r->post('/feedback/{id}', [\Align\Controllers\FeedbackController::class, 'update']);
$r->post('/feedback/{id}/delete', [\Align\Controllers\FeedbackController::class, 'delete']);
// Terms and license: public (readable before signing in)
$r->get('/terms', [\Align\Controllers\LegalController::class, 'terms']);
$r->get('/license', [\Align\Controllers\LegalController::class, 'license']);
$r->get('/license/full', [\Align\Controllers\LegalController::class, 'licenseText']);
$r->get('/license/third-party/{name:str}', [\Align\Controllers\LegalController::class, 'thirdParty']);
$r->get('/contacts', [\Align\Controllers\ContactController::class, 'index']);
$r->post('/contacts/{id}', [\Align\Controllers\ContactController::class, 'update']);
$r->get('/clients/{id}/contacts', [\Align\Controllers\ContactController::class, 'clientIndex']);
$r->post('/clients/{id}/contacts', [\Align\Controllers\ContactController::class, 'create']);
$r->get('/clients/{id}/contacts.json', [\Align\Controllers\ContactController::class, 'json']);
$r->get('/clients/{id}/budget', [\Align\Controllers\BudgetController::class, 'show']);
$r->post('/clients/{id}/budget', [\Align\Controllers\BudgetController::class, 'create']);
$r->post('/budget-lines/{id}', [\Align\Controllers\BudgetController::class, 'update']);
$r->get('/clients/{id}/report/budget', [\Align\Controllers\BudgetController::class, 'report']);
$r->post('/licenses/{id}', [\Align\Controllers\LicenseController::class, 'update']);
$r->get('/licenses/{id}/form', [\Align\Controllers\FormController::class, 'license']);
$r->get('/licenses/{id}/people', [\Align\Controllers\LicenseController::class, 'people']); // 2.19.0
$r->post('/licenses/{id}/people', [\Align\Controllers\LicenseController::class, 'assign']);
$r->get('/contacts/{id}/form', [\Align\Controllers\FormController::class, 'contact']);
$r->get('/projects/{id}/panel', [RoadmapController::class, 'panel']); // 2.54.0 the side panel
$r->post('/projects/{id}/panel', [RoadmapController::class, 'panelSave']);
$r->get('/projects/{id}/form', [\Align\Controllers\FormController::class, 'project']);
// 2.2.2 Ready to start: a project's QUOTE- ticket, made only when asked for
$r->get('/projects/{id}/start', [\Align\Controllers\ProjectTicketController::class, 'form']);
$r->post('/projects/{id}/start', [\Align\Controllers\ProjectTicketController::class, 'start']);
$r->post('/projects/{id}/snooze', [\Align\Controllers\ProjectTicketController::class, 'snooze']);
$r->post('/projects/{id}/unstart', [\Align\Controllers\ProjectTicketController::class, 'unstart']); // 2.2.2: undo "marked started"
$r->post('/projects/start-all', [\Align\Controllers\ProjectTicketController::class, 'startAll']);
$r->get('/clients/{id}/roadmap', [RoadmapController::class, 'show']);
$r->post('/clients/{id}/roadmap', [RoadmapController::class, 'create']);
$r->post('/clients/{id}/roadmap/{item}', [RoadmapController::class, 'update']);
$r->post('/clients/{id}/roadmap/{item}/move', [RoadmapController::class, 'move']);
$r->get('/clients/{id}/report/assets', [ReportController::class, 'assets']);
$r->get('/clients/{id}/report/roadmap', [ReportController::class, 'roadmap']);
$r->get('/clients/{id}/report/qbr', [ReportController::class, 'qbr']);
$r->get('/clients/{id}/report/backup', [\Align\Controllers\BackupController::class, 'report']);
$r->get('/clients/{id}/report/sla', [\Align\Controllers\ServiceController::class, 'report']);
$r->get('/clients/{id}/report/contacts', [ReportController::class, 'contacts']); // 2.24.0
$r->get('/clients/{id}/report/contacts-csv', [ReportController::class, 'contactsCsv']); // 2.24.0
$r->get('/clients/{id}/report/compliance/{fw}', [ReportController::class, 'compliance']); // 2.33.0
$r->get('/clients/{id}/report/compliance/{fw}/sign', [\Align\Controllers\DocumentSignatureController::class, 'reportForm']); // 2.34.0
$r->post('/clients/{id}/report/compliance/{fw}/sign', [\Align\Controllers\DocumentSignatureController::class, 'reportSend']);
$r->get('/clients/{id}/service-levels', [\Align\Controllers\ServiceController::class, 'client']);
$r->get('/clients/{id}/backups', [\Align\Controllers\BackupController::class, 'client']);
$r->post('/clients/{id}/backups/exempt', [\Align\Controllers\BackupController::class, 'exempt']);
$r->post('/clients/{id}/backups/claim', [\Align\Controllers\BackupController::class, 'claim']);
$r->post('/clients/{id}/backups/link', [\Align\Controllers\BackupController::class, 'link']); // 2.7.5
$r->get('/clients/{id}/devices', [ClientController::class, 'devices']);
$r->post('/clients/{id}/devices', [DeviceController::class, 'create']);
$r->get('/clients/{id}/export', [ClientController::class, 'export']);
$r->get('/clients/{id}/meetings', [MeetingController::class, 'clientIndex']);
// 2.3.0 Alignment reviews: a client measured against the MSP's own standards
$r->get('/clients/{id}/alignment', [\Align\Controllers\AlignmentController::class, 'client']);
$r->get('/clients/{id}/changes', [\Align\Controllers\ChangesController::class, 'client']); // 2.4.0 since last QBR
$r->post('/clients/{id}/alignment/start', [\Align\Controllers\AlignmentController::class, 'start']);
$r->get('/clients/{id}/alignment/review', [\Align\Controllers\AlignmentController::class, 'review']);
$r->post('/clients/{id}/alignment/review', [\Align\Controllers\AlignmentController::class, 'save']);
$r->post('/clients/{id}/alignment/review/discard', [\Align\Controllers\AlignmentController::class, 'discard']);
$r->get('/clients/{id}/alignment/reviews/{rid}', [\Align\Controllers\AlignmentController::class, 'show']);
// 2.32.0 a finished review's write-up for the owner (written with AI or by hand; the staff QBR pack prints it, never the portal's)
$r->get('/clients/{id}/alignment/reviews/{rid}/writeup', [\Align\Controllers\AiAlignmentController::class, 'edit']);
$r->post('/clients/{id}/alignment/reviews/{rid}/writeup', [\Align\Controllers\AiAlignmentController::class, 'save']);
$r->post('/clients/{id}/alignment/reviews/{rid}/writeup/ai', [\Align\Controllers\AiAlignmentController::class, 'write']);
$r->get('/clients/{id}/compliance', [ComplianceController::class, 'client']);
$r->post('/clients/{id}/compliance', [ComplianceController::class, 'assign']);
$r->get('/clients/{id}/compliance/{fw}', [ComplianceController::class, 'checklist']);
$r->post('/clients/{id}/compliance/{fw}', [ComplianceController::class, 'save']);
$r->post('/clients/{id}/compliance/{fw}/remove', [ComplianceController::class, 'unassign']);
$r->get('/clients/{id}/compliance/{fw}/export', [ComplianceController::class, 'export']);
// 2.57.0 each control saves by itself (public/assets/checklist.js)
$CK = \Align\Controllers\ChecklistController::class;
$r->get('/clients/{id}/compliance/{fw}/controls/token', [$CK, 'token']);
$r->post('/clients/{id}/compliance/{fw}/controls/bulk', [$CK, 'bulk']);
$r->post('/clients/{id}/compliance/{fw}/controls/undo', [$CK, 'undo']);
$r->post('/clients/{id}/compliance/{fw}/controls/project', [$CK, 'project']);
$r->post('/clients/{id}/compliance/{fw}/projects/{pid}/settle', [$CK, 'settle']);
$r->get('/clients/{id}/compliance/{fw}/controls/{control}', [$CK, 'detail']);
$r->post('/clients/{id}/compliance/{fw}/controls/{control}', [$CK, 'save']);
$r->post('/clients/{id}/compliance/{fw}/controls/{control}/proof', [$CK, 'proof']);
$r->post('/clients/{id}/compliance/{fw}/controls/{control}/proof/{pid}/remove', [$CK, 'proofRemove']);
$RV = \Align\Controllers\ComplianceReviewController::class; // 2.60.0 yearly reviews and audit packages
$r->get('/clients/{id}/compliance/{fw}/reviews', [$RV, 'index']);
$r->post('/clients/{id}/compliance/{fw}/reviews', [$RV, 'update']);
$r->get('/clients/{id}/compliance/{fw}/package', [$RV, 'package']);
$r->post('/clients/{id}/compliance/{fw}/package', [$RV, 'make']);
$r->get('/clients/{id}/compliance-reviews/{rid}', [$RV, 'show']);
$r->post('/clients/{id}/compliance-reviews/{rid}', [$RV, 'share']);
$r->get('/clients/{id}/compliance-packages/{pid}', [$RV, 'download']);
$r->get('/clients/{id}/compliance/{fw}/setup', [\Align\Controllers\ComplianceSetupController::class, 'show']); // 2.40.0 guided setup
$r->post('/clients/{id}/compliance/{fw}/setup/{action:str}', [\Align\Controllers\ComplianceSetupController::class, 'action']);
$r->post('/clients/{id}/compliance-tasks/{tid}/done', [\Align\Controllers\ComplianceSetupController::class, 'taskDone']); // 2.40.0 recurring tasks
$r->post('/clients/{id}/compliance-tasks/{tid}', [\Align\Controllers\ComplianceSetupController::class, 'taskSave']);
$r->get('/clients/{id}/evidence', [\Align\Controllers\EvidenceController::class, 'client']); // 2.18.0 evidence check (Phase 4 gate)
$r->post('/clients/{id}/evidence', [\Align\Controllers\EvidenceController::class, 'save']);

// Devices
$r->get('/devices/unassigned', [DeviceController::class, 'unassigned']);
$r->get('/devices', [DeviceController::class, 'index']);
$r->get('/devices/export', [DeviceController::class, 'export']);
$r->get('/todo', [\Align\Controllers\TodoController::class, 'index']);
// 2.52.0 the work list: owners, snoozes and action items
$r->post('/todo/assign', [\Align\Controllers\WorkController::class, 'assign']);
$r->post('/todo/snooze', [\Align\Controllers\WorkController::class, 'snooze']);
$r->post('/todo/wake', [\Align\Controllers\WorkController::class, 'wake']);
$r->post('/todo/items', [\Align\Controllers\WorkController::class, 'create']);
$r->get('/todo/items/{id}/form', [\Align\Controllers\WorkController::class, 'form']);
$r->post('/todo/items/{id}', [\Align\Controllers\WorkController::class, 'update']);
$r->post('/todo/items/{id}/done', [\Align\Controllers\WorkController::class, 'done']);
$r->post('/todo/items/{id}/reopen', [\Align\Controllers\WorkController::class, 'reopen']);
$r->post('/todo/items/{id}/delete', [\Align\Controllers\WorkController::class, 'delete']);
$r->get('/search', [\Align\Controllers\TodoController::class, 'search']);
$r->get('/search/quick', [\Align\Controllers\TodoController::class, 'quick']); // 2.51.0 Find anything (Ctrl K), JSON
$r->get('/libraries', [\Align\Controllers\LibraryController::class, 'index']); // 2.16.0
$r->get('/clients/{id}/reports', [\Align\Controllers\TodoController::class, 'clientReports']);
$r->post('/devices/bulk-type', [DeviceController::class, 'bulkType']);
$r->get('/devices/{id}', [DeviceController::class, 'show']);
$r->get('/devices/{id}/panel', [DeviceController::class, 'panel']); // 2.54.0 the side panel
$r->post('/devices/{id}/panel', [DeviceController::class, 'panelSave']);
$r->post('/list-views', [\Align\Controllers\ListViewController::class, 'create']); // 2.54.0 My views
$r->post('/list-views/{id}', [\Align\Controllers\ListViewController::class, 'update']);
$r->post('/devices/{id}/push', [DeviceController::class, 'push']);
$r->post('/devices/{id}/psa-sync', [DeviceController::class, 'toggleSync']);
$r->post('/devices/{id}/itflow-sync', [DeviceController::class, 'toggleSync']); // before 1.28
$r->post('/devices/{id}/restore', [DeviceController::class, 'restore']);
$r->post('/devices/{id}/psa-retired', [DeviceController::class, 'psaRetired']); // 2.48.0
$r->post('/devices/{id}/replacement', [DeviceController::class, 'replacement']);
$r->post('/clients/{id}/devices/replacement', [DeviceController::class, 'bulkReplacement']);
$r->post('/clients/{id}/devices/projects', [DeviceController::class, 'makeProjects']);
$r->post('/devices/{id}', [DeviceController::class, 'save']);
$r->post('/devices/{id}/delete', [DeviceController::class, 'delete']);

// Meetings & calendar
$r->get('/meetings', [MeetingController::class, 'index']);
$r->post('/meetings', [MeetingController::class, 'create']);
$r->get('/meetings/{id}', [MeetingController::class, 'show']);
$r->post('/meetings/{id}', [MeetingController::class, 'update']);
$r->post('/meetings/{id}/delete', [MeetingController::class, 'delete']);
$r->post('/meetings/{id}/notes', [MeetingController::class, 'notes']); // 2.53.0 saved as typed (JSON)
$r->post('/meetings/{id}/decide', [MeetingController::class, 'decide']); // 2.53.0
$r->get('/meetings/{id}/ics', [MeetingController::class, 'ics']);
// 2.31.0 AI meeting prep: draft an agenda; turn the notes into roadmap items, decisions and a follow-up (reviewed first)
$r->post('/meetings/{id}/ai-agenda', [\Align\Controllers\AiMeetingController::class, 'agenda']);
$r->post('/meetings/{id}/ai-actions', [\Align\Controllers\AiMeetingController::class, 'actions']);
$r->get('/meetings/{id}/ai-actions/{aid}', [\Align\Controllers\AiMeetingController::class, 'actionsShow']);
$r->post('/meetings/{id}/ai-actions/{aid}', [\Align\Controllers\AiMeetingController::class, 'actionsUpdate']);
$r->get('/calendar', [MeetingController::class, 'calendar']);
$r->get('/calendar/events', [MeetingController::class, 'events']);
$r->post('/calendar/feed', [MeetingController::class, 'feedToken']);
$r->get('/account/calendar/connect', [\Align\Controllers\CalendarController::class, 'connect']); // 2.23.0 Outlook calendars
$r->get('/account/calendar/callback', [\Align\Controllers\CalendarController::class, 'callback']);
$r->post('/account/calendar/sync', [\Align\Controllers\CalendarController::class, 'sync']);
$r->post('/account/calendar/disconnect', [\Align\Controllers\CalendarController::class, 'disconnect']);
$r->post('/integrations/email/calendars/{id}/disconnect', [\Align\Controllers\CalendarController::class, 'adminDisconnect']);
$r->get('/ics/{token:str}', [MeetingController::class, 'feed']);

// Documents
$r->get('/documents', [DocumentController::class, 'index']);
$r->post('/documents', [DocumentController::class, 'create']);
$r->post('/documents/upload', [DocumentController::class, 'upload']); // 2.20.0 uploaded files
$r->get('/documents/templates', [DocumentController::class, 'templates']);
$r->post('/documents/templates', [DocumentController::class, 'templateCreate']);
$r->get('/documents/templates/{id}', [DocumentController::class, 'templateShow']);
$r->post('/documents/templates/{id}', [DocumentController::class, 'templateSave']);
$r->post('/documents/templates/{id}/corrections/{cid}', [\Align\Controllers\CorrectionController::class, 'template']); // 2.38.3
$r->get('/documents/add', [\Align\Controllers\DocumentAddController::class, 'show']); // 2.58.0 the one way to start a document
$r->get('/documents/status', [DocumentController::class, 'status']);
$r->post('/documents/{id}/no-sign', [\Align\Controllers\DocumentAddController::class, 'noSign']);
$r->post('/clients/{id}/required-documents', [\Align\Controllers\DocumentAddController::class, 'standIn']);
$r->get('/documents/{id}', [DocumentController::class, 'show']);
$r->post('/documents/{id}/save', [DocumentController::class, 'save']);
$r->post('/documents/{id}/publish', [\Align\Controllers\DocumentPublishController::class, 'publish']); // 2.47.0
$r->post('/documents/{id}/discard', [\Align\Controllers\DocumentPublishController::class, 'discard']);
$r->post('/documents/{id}/archive', [\Align\Controllers\DocumentPublishController::class, 'archive']);
$r->post('/documents/{id}/facts', [\Align\Controllers\DocumentFactsController::class, 'fill']); // 2.39.0 Fill from client details
$r->post('/documents/{id}/presence', [DocumentController::class, 'presence']);
$r->get('/documents/{id}/content', [DocumentController::class, 'content']);
$r->get('/documents/{id}/print', [DocumentController::class, 'print']);
$r->get('/documents/{id}/file', [DocumentController::class, 'file']); // 2.20.0
$r->post('/documents/{id}/file', [DocumentController::class, 'replace']);
$r->post('/documents/{id}/details', [DocumentController::class, 'details']);
$r->post('/documents/{id}/import', [DocumentController::class, 'import']);
$r->post('/documents/{id}/portal', [DocumentController::class, 'portalShare']);
$r->post('/documents/{id}/delete', [DocumentController::class, 'delete']);
// 2.34.0 send a client document for signature (techs and admins; the PDFs for any staff role)
$DS = \Align\Controllers\DocumentSignatureController::class;
$r->post('/documents/{id}/signatures', [$DS, 'send']);
$r->post('/documents/{id}/signatures/{rid}/resend', [$DS, 'resend']);
$r->post('/documents/{id}/signatures/{rid}/remind', [$DS, 'remind']);
$r->post('/documents/{id}/signatures/{rid}/cancel', [$DS, 'cancel']);
$r->post('/documents/{id}/signatures/{rid}/countersign', [$DS, 'countersign']);
$r->post('/documents/{id}/signatures/{rid}/again', [$DS, 'again']);
$r->post('/documents/{id}/signatures/{rid}/block-ok', [$DS, 'blockOk']); // 2.56.0
$r->post('/documents/{id}/signatures/{rid}/signers/{sid}/link', [$DS, 'linkFor']); // (2.34.0) a link for one signer, not emailed
$r->get('/documents/{id}/signatures/{rid}/pdf', [$DS, 'pdf']);
// 2.34.0 ask staff to acknowledge a client document (techs and admins; the record and the PDF for any staff role)
$DA = \Align\Controllers\DocumentAckController::class;
$r->post('/documents/{id}/acknowledgments', [$DA, 'send']);
$r->post('/documents/{id}/acknowledgments/{rid}/add', [$DA, 'add']);
$r->post('/documents/{id}/acknowledgments/{rid}/remind', [$DA, 'remind']);
$r->post('/documents/{id}/acknowledgments/{rid}/resend', [$DA, 'resend']);
$r->post('/documents/{id}/acknowledgments/{rid}/cancel', [$DA, 'cancel']);
$r->post('/documents/{id}/acknowledgments/{rid}/again', [$DA, 'again']);
$r->post('/documents/{id}/acknowledgments/{rid}/people/{sid}/link', [$DA, 'linkFor']); // (2.34.0)
$r->post('/documents/{id}/acknowledgments/{rid}/evidence', [$DA, 'evidence']);
$r->get('/documents/{id}/acknowledgments/{rid}/record', [$DA, 'record']);
$r->post('/documents/{id}/acknowledgments/{rid}/record', [$DA, 'recordSave']);
$r->get('/documents/{id}/acknowledgments/{rid}/pdf', [$DA, 'pdf']);
$r->get('/documents/{id}/compare', [DocumentController::class, 'compare']); // 2.59.0
$r->get('/documents/{id}/versions/{vid}', [DocumentController::class, 'version']);
$r->post('/documents/{id}/versions/{vid}/restore', [DocumentController::class, 'restore']);
$r->get('/clients/{id}/documents', [DocumentController::class, 'clientIndex']);
$r->post('/clients/{id}/document-facts', [\Align\Controllers\DocumentFactsController::class, 'save']); // 2.39.0 client details for documents
$r->post('/clients/{id}/document-facts/drafts', [\Align\Controllers\DocumentFactsController::class, 'drafts']);
// 2.41.0 form-based documents: the client's answers, the form per template, and the Documents overview's actions
$DF = \Align\Controllers\DocumentFormController::class;
$r->get('/clients/{id}/document-answers', [$DF, 'form']);
$r->post('/clients/{id}/document-answers', [$DF, 'save']);
$r->post('/clients/{id}/document-answers/suggest', [$DF, 'suggest']);
$r->post('/clients/{id}/document-answers/dismiss', [$DF, 'dismiss']);
$r->post('/clients/{id}/document-answers/ask', [$DF, 'ask']); // 2.44.0 questions for the client (Docs\ClientFields)
$r->post('/clients/{id}/document-answers/review', [$DF, 'review']);
$r->post('/clients/{id}/document-answers/cancel', [$DF, 'cancel']);
$r->post('/documents/{id}/fields', [$DF, 'update']);
$r->post('/documents/{id}/reviewed', [$DF, 'reviewed']);
$r->post('/documents/{id}/owner', [$DF, 'owner']);

// Onboarding → Contracts (2.2)
$K = \Align\Controllers\ContractController::class;
$KT = \Align\Controllers\ContractTemplateController::class;
$r->get('/contracts', [$K, 'index']);
$r->post('/contracts', [$K, 'create']);
$r->post('/contracts/upload', [$K, 'upload']);
$r->get('/contracts/verify', [$K, 'verify']);
$r->post('/contracts/verify', [$K, 'verify']);
$r->get('/contracts/templates', [$KT, 'index']);
$r->post('/contracts/templates', [$KT, 'create']);
$r->post('/contracts/templates/import', [$KT, 'import']);
$r->post('/contracts/templates/settings', [$KT, 'settings']);
$r->get('/contracts/templates/{id}', [$KT, 'show']);
$r->post('/contracts/templates/{id}', [$KT, 'save']);
$r->post('/contracts/templates/{id}/preview', [$KT, 'preview']);
$r->get('/contracts/templates/{id}/pdf', [$KT, 'pdf']);
$r->post('/contracts/templates/{id}/duplicate', [$KT, 'duplicate']);
$r->post('/contracts/templates/{id}/delete', [$KT, 'delete']);
$r->get('/contracts/templates/{id}/export', [$KT, 'export']);
$r->get('/contracts/templates/{id}/source', [$KT, 'source']);
$r->post('/contracts/templates/{id}/pdf', [$KT, 'replacePdf']);
$r->get('/contracts/{id}', [$K, 'show']);
$r->post('/contracts/{id}', [$K, 'save']);
$r->post('/contracts/{id}/preview', [$K, 'preview']);
$r->get('/contracts/{id}/pdf', [$K, 'pdf']);
$r->get('/contracts/{id}/source', [$K, 'source']);
$r->post('/contracts/{id}/send', [$K, 'send']);
$r->post('/contracts/{id}/remind', [$K, 'remind']);
$r->post('/contracts/{id}/countersign', [$K, 'countersign']);
$r->post('/contracts/{id}/void', [$K, 'void']);
$r->post('/contracts/{id}/delete', [$K, 'delete']);
$r->post('/contracts/{id}/client', [$K, 'client']);
$r->post('/contracts/{id}/onboarding/skip', [\Align\Controllers\OnboardingController::class, 'skip']); // 2.35.2 "Not needed" on New clients
$r->post('/contracts/{id}/onboarding/unskip', [\Align\Controllers\OnboardingController::class, 'unskip']);
$r->post('/contracts/{id}/details', [$K, 'details']);
$r->get('/onboarding', [\Align\Controllers\OnboardingController::class, 'overview']);

// Reports
// Integrations (1.15): every connected service has a page generated from Integrations\Registry
$E = \Align\Controllers\EmailController::class;
$I = \Align\Controllers\IntegrationController::class;
$r->get('/integrations', [$I, 'index']);
$r->get('/integrations/email', [$E, 'index']);
$r->post('/integrations/email', [$E, 'save']);
$r->post('/integrations/email/test', [$E, 'test']);
$r->get('/integrations/email/connect', [$E, 'connect']);
$r->post('/integrations/email/disconnect', [$E, 'disconnect']);
$r->post('/integrations/email/setup/start', [$E, 'setupStart']); // 2.23.0
$r->post('/integrations/email/setup/finish', [$E, 'setupFinish']);
$r->post('/integrations/email/setup/cancel', [$E, 'setupCancel']);
$r->post('/integrations/email/setup/forget', [$E, 'setupForget']);
$r->post('/integrations/email/setup/rotate', [$E, 'setupRotate']);
// 2.6.0 Microsoft 365 for clients (before the generic integration routes)
$M = \Align\Controllers\M365Controller::class;
$r->get('/integrations/microsoft-365', [$M, 'index']);
$r->post('/integrations/microsoft-365/setup', [$M, 'setupStart']);
$r->post('/integrations/microsoft-365/setup/finish', [$M, 'setupFinish']);
$r->post('/integrations/microsoft-365/manual', [$M, 'saveManual']);
$r->post('/integrations/microsoft-365/rotate', [$M, 'rotate']);
$r->post('/integrations/microsoft-365/forget', [$M, 'forget']);
$r->post('/integrations/microsoft-365/prices', [$M, 'savePrices']);
// 2.6.3 Google Workspace for clients (before the generic integration routes)
$G = \Align\Controllers\GoogleController::class;
$r->get('/integrations/google-workspace', [$G, 'index']);
$r->post('/integrations/google-workspace/key', [$G, 'saveKey']);
$r->post('/integrations/google-workspace/forget', [$G, 'forget']);
$r->post('/integrations/google-workspace/prices', [$G, 'savePrices']);
$r->post('/clients/{id}/gws/connect', [$G, 'connect']);
$r->post('/clients/{id}/gws/sync', [$G, 'sync']);
$r->post('/clients/{id}/gws/disconnect', [$G, 'disconnect']);
$r->post('/clients/{id}/gws/dupes', [$G, 'dupes']);
// 2.7.4: a client's email domains (EmailAuthController; Check now moved from GoogleController)
$r->post('/clients/{id}/email-auth/check', [\Align\Controllers\EmailAuthController::class, 'check']);
$r->post('/clients/{id}/email-domains', [\Align\Controllers\EmailAuthController::class, 'add']);
$r->post('/clients/{id}/email-domains/selectors', [\Align\Controllers\EmailAuthController::class, 'selectors']);
$r->post('/clients/{id}/email-domains/remove', [\Align\Controllers\EmailAuthController::class, 'remove']);
// 2.7.0 Security awareness training uploads
$r->post('/clients/{id}/sat', [\Align\Controllers\SatController::class, 'upload']);
$r->post('/clients/{id}/sat/{sid}/delete', [\Align\Controllers\SatController::class, 'delete']);
$r->post('/clients/{id}/sat/refresh', [\Align\Controllers\SatController::class, 'refresh']); // 2.7.2
$r->get('/clients/{id}/sat/report/{rid:str}', [\Align\Controllers\SatController::class, 'report']); // 2.7.2
$r->post('/clients/{id}/sat/knowbe4', [\Align\Controllers\SatController::class, 'knowbe4Save']); // 2.14.0
$r->post('/clients/{id}/sat/knowbe4/remove', [\Align\Controllers\SatController::class, 'knowbe4Remove']); // 2.14.0
// 2.15.0 Tech closet
$r->get('/closet', [\Align\Controllers\ClosetController::class, 'index']);
$r->post('/closet/items', [\Align\Controllers\ClosetController::class, 'createMsp']);
$r->post('/closet/offices', [\Align\Controllers\ClosetController::class, 'office']);
$r->get('/closet/items/{id}', [\Align\Controllers\ClosetController::class, 'item']);
$r->post('/closet/items/{id}', [\Align\Controllers\ClosetController::class, 'update']);
$r->post('/closet/items/{id}/checkout', [\Align\Controllers\ClosetController::class, 'checkoutItem']);
$r->post('/closet/checkouts/{id}/checkin', [\Align\Controllers\ClosetController::class, 'checkin']);
$r->get('/clients/{id}/closet', [\Align\Controllers\ClosetController::class, 'client']);
$r->post('/clients/{id}/closet/items', [\Align\Controllers\ClosetController::class, 'createClient']);
$r->post('/clients/{id}/closet/spare', [\Align\Controllers\ClosetController::class, 'spareClient']);
$r->post('/devices/{id}/spare', [\Align\Controllers\ClosetController::class, 'spare']);
$r->post('/devices/{id}/checkout', [\Align\Controllers\ClosetController::class, 'checkoutDevice']);
$r->get('/clients/{id}/connectors', [\Align\Controllers\ConnectorsController::class, 'client']); // 2.6.1
$r->post('/clients/{id}/m365/connect', [$M, 'connect']);
$r->post('/clients/{id}/m365/link', [$M, 'link']);
$r->post('/clients/{id}/m365/confirm', [$M, 'confirm']);
$r->post('/clients/{id}/m365/reject', [$M, 'reject']);
$r->post('/clients/{id}/m365/sync', [$M, 'sync']);
$r->post('/clients/{id}/m365/disconnect', [$M, 'disconnect']);
$r->post('/clients/{id}/m365/own', [$M, 'saveOwn']);
$r->post('/clients/{id}/m365/dupes', [$M, 'dupes']);
$r->get('/m365/consent', [$M, 'consent']); // public: Microsoft sends the client's admin back here
$r->get('/integrations/{key:str}', [$I, 'show']);
$r->post('/integrations/ai/models', [$I, 'aiModels']); // 2.59.0
$r->post('/integrations/{key:str}', [$I, 'save']);
$r->post('/integrations/{key:str}/test', [$I, 'test']);
// The OAuth redirect URI registered in Entra / Google Cloud stays at /settings/email/callback
$r->get('/settings/email/callback', [$E, 'callback']);
$r->get('/settings/email/connect', [$E, 'connect']);
$r->get('/settings/notifications', [$E, 'notificationsPage']);
$r->post('/settings/notifications', [$E, 'notifications']);
$r->get('/settings/notifications/log', [$E, 'log']);
$r->post('/settings/notifications/log/{id}', [$E, 'logAction']);
$r->post('/settings/notifications/run', [$E, 'run']);
$r->get('/settings/notifications/preview/{key:str}', [$E, 'preview']);
$r->post('/settings/notifications/digest/{key:str}', [$E, 'sendDigest']);
// Old addresses (bookmarks)
$r->get('/settings/email', fn() => redirect('/integrations/email'));
$r->get('/settings/email/log', fn() => redirect('/settings/notifications/log'));
$r->get('/reports', [ReportController::class, 'index']);
$r->get('/reports/portfolio', [ReportController::class, 'portfolio']);
$r->get('/reports/backups', [\Align\Controllers\BackupController::class, 'portfolio']);
$r->get('/reports/sla', [\Align\Controllers\ServiceController::class, 'portfolio']);

// Compliance
$r->get('/compliance', [ComplianceController::class, 'overview']);
$r->get('/compliance/evidence', [\Align\Controllers\EvidenceController::class, 'report']); // 2.18.0
$r->get('/compliance/evidence/export', [\Align\Controllers\EvidenceController::class, 'export']);
$r->get('/frameworks', [ComplianceController::class, 'frameworks']);
$r->post('/frameworks', [ComplianceController::class, 'frameworkCreate']);
$r->get('/frameworks/{id}', [ComplianceController::class, 'frameworkShow']);
$r->post('/frameworks/{id}', [ComplianceController::class, 'frameworkSave']);
$r->post('/frameworks/{id}/corrections/{cid}', [\Align\Controllers\CorrectionController::class, 'framework']); // 2.38.3

// Integrations
$r->get('/mapping', [MappingController::class, 'index']);
$r->post('/mapping', [MappingController::class, 'save']);
$r->post('/mapping/create-clients', [MappingController::class, 'createClients']);
$r->get('/mapping/backups', [MappingController::class, 'backups']);
$r->post('/mapping/backups', [MappingController::class, 'saveBackups']);
$r->post('/mapping/backups/bulk', [MappingController::class, 'bulkBackups']);
$r->get('/sync', [SyncController::class, 'index']);
$r->post('/sync', [SyncController::class, 'run']);
$r->get('/sync/{id}', [SyncController::class, 'show']);

// Admin
$S = \Align\Controllers\SystemController::class;
$r->get('/settings/standards', [\Align\Controllers\StandardsController::class, 'index']); // 2.3.0: the alignment standards library
$r->post('/settings/standards', [\Align\Controllers\StandardsController::class, 'save']);
$r->post('/settings/standards/categories', [\Align\Controllers\StandardsController::class, 'category']);
$r->get('/settings/standards/export', [\Align\Controllers\StandardsController::class, 'export']);
$r->post('/settings/standards/import', [\Align\Controllers\StandardsController::class, 'import']);
$r->post('/settings/standards/starter', [\Align\Controllers\StandardsController::class, 'starter']);
$r->get('/settings/diagnostics', [\Align\Controllers\DiagnosticsController::class, 'index']); // 2.2.3
$r->get('/settings/diagnostics/report', [\Align\Controllers\DiagnosticsController::class, 'report']);
$r->get('/settings/system', [$S, 'index']);
$r->post('/settings/system/check', [$S, 'check']);
$r->post('/settings/system/update', [$S, 'update']);
$r->post('/settings/system/backup', [$S, 'backup']);
$r->post('/settings/system/download/{id:str}', [$S, 'download']);
$r->post('/settings/system/safety/{name:str}/download', [$S, 'safetyDownload']);
$r->post('/settings/system/safety/{name:str}/delete', [$S, 'safetyDelete']);
$r->post('/settings/system/upload', [$S, 'upload']);
$r->post('/settings/system/upload/discard', [$S, 'discard']);
$r->post('/settings/system/verify', [$S, 'verify']);
$r->post('/settings/system/restore', [$S, 'restore']);
$r->post('/settings/system/keycheck', [$S, 'keycheck']);
$r->post('/settings/system/legacy/delete', [$S, 'legacyDelete']);
$r->post('/settings/system/settings', [$S, 'saveSettings']);
$r->get('/settings/system/jobs/{id:str}', [$S, 'jobStatus']);
$r->get('/settings/system/jobs/{id:str}/log', [$S, 'jobLog']);
$O = \Align\Controllers\OnboardingController::class;
$A = \Align\Controllers\ApiSettingsController::class;
$r->get('/settings/api', [$A, 'index']);
$r->post('/settings/api/toggle', [$A, 'toggle']);
$r->post('/settings/api/keys', [$A, 'create']);
$r->get('/settings/api/keys/{id}', [$A, 'edit']);
$r->post('/settings/api/keys/{id}', [$A, 'update']);
$r->get('/settings/api/docs', [$A, 'docs']);
$r->get('/settings/api/openapi.json', [$A, 'openapi']);
$r->get('/settings/onboarding', [$O, 'settings']);
$r->post('/settings/onboarding', [$O, 'saveSettings']);
$r->post('/settings/onboarding/templates', [$O, 'templateNew']);
$r->get('/settings/onboarding/templates/{id}', [$O, 'template']);
$r->post('/settings/onboarding/templates/{id}', [$O, 'templateSave']);
$r->get('/settings/onboarding/export', [$O, 'export']);
$r->post('/settings/onboarding/import', [$O, 'import']);
$r->get('/clients/{id}/onboarding', [$O, 'client']);
$r->post('/clients/{id}/onboarding/send', [$O, 'send']);
$r->post('/clients/{id}/onboarding/revoke', [$O, 'revoke']);
$r->post('/clients/{id}/onboarding/status', [$O, 'status']);
$r->get('/settings', [SettingsController::class, 'index']);
// 2.43.0 Settings → Sign-in: Microsoft 365 sign-in (admins)
$SSO = \Align\Controllers\SsoController::class;
$r->get('/settings/sign-in', [$SSO, 'index']);
$r->post('/settings/sign-in', [$SSO, 'save']);
$r->post('/settings/sign-in/setup/start', [$SSO, 'setupStart']);
$r->post('/settings/sign-in/setup/finish', [$SSO, 'setupFinish']);
$r->post('/settings/sign-in/setup/cancel', [$SSO, 'setupCancel']);
$r->post('/settings/sign-in/manual', [$SSO, 'manual']);
$r->post('/settings/sign-in/forget', [$SSO, 'forget']);
$r->post('/settings/sign-in/rotate', [$SSO, 'rotate']);
$r->post('/settings/sign-in/test', [$SSO, 'test']);
$r->post('/settings/sign-in/link/{id}', [$SSO, 'link']);
$r->post('/users/{id}/m365-unlink', [$SSO, 'unlink']);
$r->get('/settings/planning', [SettingsController::class, 'planning']);
$r->post('/settings/asset-types', [\Align\Controllers\AssetTypeController::class, 'create']); // 2.25.0
$r->post('/settings/asset-types/{id}', [\Align\Controllers\AssetTypeController::class, 'update']);
$r->post('/settings/asset-types/{id}/delete', [\Align\Controllers\AssetTypeController::class, 'delete']);
$r->get('/settings/checks', [SettingsController::class, 'checks']); // 2.16.0
$r->post('/settings', [SettingsController::class, 'save']);
$r->post('/settings/test', [SettingsController::class, 'test']);
$r->get('/settings/os', [SettingsController::class, 'os']);
$r->get('/settings/branding', [BrandingController::class, 'show']);
$r->post('/settings/branding', [BrandingController::class, 'save']);
$r->get('/branding/logo', [BrandingController::class, 'logo']);
$r->get('/branding/logo-light', [BrandingController::class, 'lightLogo']); // 2.2.4: the light mode logo
$r->get('/branding/favicon', [BrandingController::class, 'favicon']); // 2.5.1: the browser icon
$r->get('/favicon.ico', [BrandingController::class, 'favicon']); // ...also where browsers look on pages without a <link rel="icon"> (PDFs, images)
$r->get('/branding/background/{kind:str}', [BrandingController::class, 'background']);
$r->post('/settings/os', [SettingsController::class, 'osSave']);
// Demo data (1.41)
$r->post('/demo/load', [\Align\Controllers\DemoController::class, 'load']);
$r->post('/demo/remove', [\Align\Controllers\DemoController::class, 'remove']);
// First-run setup wizard (1.40)
$r->get('/setup', [\Align\Controllers\SetupController::class, 'index']);
$r->post('/setup/company', [\Align\Controllers\SetupController::class, 'saveCompany']);
$r->post('/setup/finish', [\Align\Controllers\SetupController::class, 'finish']);
$r->post('/setup/{step:str}/skip', [\Align\Controllers\SetupController::class, 'skip']);
$r->get('/setup/{step:str}', [\Align\Controllers\SetupController::class, 'show']);
$r->get('/users', [UserController::class, 'index']);
$r->post('/users', [UserController::class, 'create']);
$r->post('/users/{id}', [UserController::class, 'update']);
$r->get('/audit', [AuditController::class, 'index']);
$r->post('/audit/verify', [AuditController::class, 'verify']);

$r->get('/account', [AccountController::class, 'show']);
$r->post('/account/password', [AccountController::class, 'password']);
$r->post('/account/avatar', [AccountController::class, 'avatar']);
$r->get('/users/{id}/avatar', [UserController::class, 'avatar']);
$r->post('/account/2fa', [AccountController::class, 'twoFactor']);
$r->post('/account/notifications', [AccountController::class, 'notifications']);
$r->post('/account/appearance', [AccountController::class, 'appearance']);
$r->post('/account/remembered', [AccountController::class, 'remembered']);

// Client portal access (staff side)
$r->get('/clients/{id}/portal', [PortalAdminController::class, 'show']);
$r->post('/clients/{id}/suggestions/{sid}/decline', [PortalAdminController::class, 'declineSuggestion']);
$r->post('/clients/{id}/portal', [PortalAdminController::class, 'create']);
$r->post('/clients/{id}/portal/health', [PortalAdminController::class, 'health']); // 2.5.0
$r->post('/portal-users/{id}', [PortalAdminController::class, 'update']);
$r->get('/portal-users', [PortalAdminController::class, 'index']);
$r->post('/portal-users/settings', [PortalAdminController::class, 'settings']);

// Client portal (separate session; every page is scoped to the signed-in client user's own client)
$r->get('/portal/terms', [PortalController::class, 'terms']);
$r->get('/portal/login', [PortalController::class, 'loginForm']);
$r->post('/portal/login', [PortalController::class, 'login']);
$r->get('/portal/forgot', [PortalController::class, 'forgotForm']);
$r->post('/portal/forgot', [PortalController::class, 'forgot']);
$r->get('/portal/login/2fa', [PortalController::class, 'twoFactorForm']);
$r->post('/portal/login/2fa', [PortalController::class, 'twoFactor']);
$r->post('/portal/logout', [PortalController::class, 'logout']);
$r->get('/portal/session/ping', [PortalController::class, 'ping']);
// Client onboarding page (private link from the welcome email; no sign-in)
$W = \Align\Controllers\WelcomeController::class;
$r->get('/portal/welcome/{token:str}', [$W, 'show']);
$r->post('/portal/welcome/{token:str}/contacts', [$W, 'contacts']);
$r->post('/portal/welcome/{token:str}/review', [$W, 'review']);
$r->post('/portal/welcome/{token:str}/transition', [$W, 'transition']);
$r->post('/portal/welcome/{token:str}/request/{kind:str}', [$W, 'request']);
$r->post('/portal/welcome/{token:str}/finish', [$W, 'finish']);
$r->get('/portal/welcome/{token:str}/guide/{id}', [$W, 'guide']);
// Contract signing page (private link from the contract email; no sign-in) (2.2)
$SG = \Align\Controllers\SignController::class;
$r->get('/portal/sign/{token:str}', [$SG, 'show']);
$r->post('/portal/sign/{token:str}', [$SG, 'sign']);
$r->post('/portal/sign/{token:str}/code', [$SG, 'code']);
$r->post('/portal/sign/{token:str}/verify', [$SG, 'verify']);
$r->post('/portal/sign/{token:str}/decline', [$SG, 'decline']);
$r->get('/portal/sign/{token:str}/pdf', [$SG, 'pdf']);
$r->get('/portal/sign/{token:str}/source', [$SG, 'source']);
// Document signing page (private link from the email; no sign-in) (2.34.0)
$DSG = \Align\Controllers\DocSignController::class;
$r->get('/portal/docsign/{token:str}', [$DSG, 'show']);
$r->post('/portal/docsign/{token:str}', [$DSG, 'sign']);
$r->post('/portal/docsign/{token:str}/code', [$DSG, 'code']);
$r->post('/portal/docsign/{token:str}/verify', [$DSG, 'verify']);
$r->post('/portal/docsign/{token:str}/decline', [$DSG, 'decline']);
$r->get('/portal/docsign/{token:str}/file', [$DSG, 'file']);
$r->get('/portal/docsign/{token:str}/pdf', [$DSG, 'pdf']);
$r->get('/portal/signatures/{id}', [PortalController::class, 'signature']);
// Acknowledgment page (private link from the email; no sign-in) (2.34.0)
$DAK = \Align\Controllers\DocAckController::class;
$r->get('/portal/answers-open/{id}', [PortalController::class, 'answers']); // 2.40.0 a portal user's own question link
$r->get('/portal/answers/{token:str}', [\Align\Controllers\ClientAnswerController::class, 'show']); // 2.40.0 compliance questions for the client
$r->post('/portal/answers/{token:str}', [\Align\Controllers\ClientAnswerController::class, 'save']);
$r->get('/portal/details-open/{id}', [PortalController::class, 'details']); // 2.44.0 a portal user's own document details link
$r->get('/portal/details/{token:str}', [\Align\Controllers\ClientFieldsController::class, 'show']); // 2.44.0 answers for documents, for the client
$r->post('/portal/details/{token:str}', [\Align\Controllers\ClientFieldsController::class, 'save']);
$r->get('/portal/docack/{token:str}', [$DAK, 'show']);
$r->post('/portal/docack/{token:str}', [$DAK, 'acknowledge']);
$r->get('/portal/docack/{token:str}/file', [$DAK, 'file']);
$r->get('/portal/acknowledgments/{id}', [PortalController::class, 'acknowledgment']);
$r->get('/portal/invite/{token:str}', [PortalController::class, 'inviteForm']);
$r->post('/portal/invite/{token:str}', [PortalController::class, 'invite']);
$r->get('/portal', [PortalController::class, 'home']);
$r->get('/portal/roadmap', [PortalController::class, 'roadmap']);
$r->get('/portal/changes', [PortalController::class, 'changes']); // 2.4.0
$r->post('/portal/projects/{id}/decide', [PortalController::class, 'decide']);
$r->get('/portal/budget', [PortalController::class, 'budget']);
$r->get('/portal/licensing', [PortalController::class, 'licensing']);
$r->get('/portal/vendors', [PortalController::class, 'vendors']); // 2.10.0
// 2.35.0 the PSA's tickets, quotes and shared documents (ITFlow; Portal\Support)
$r->get('/portal/tickets', [PortalSupportController::class, 'tickets']);
$r->post('/portal/tickets', [PortalSupportController::class, 'open']);
$r->get('/portal/tickets/{id}', [PortalSupportController::class, 'ticket']);
$r->get('/portal/tickets/{id}/reply', [PortalSupportController::class, 'reply']);
$r->get('/portal/quotes', [PortalSupportController::class, 'quotes']);
$r->get('/portal/quotes/{id}/open', [PortalSupportController::class, 'quote']);
$r->get('/portal/shared/{id}', [PortalSupportController::class, 'document']);
$r->get('/portal/closet', [PortalClosetController::class, 'closet']); // 2.15.0
$r->post('/portal/closet/items/{id}/checkout', [PortalClosetController::class, 'closetCheckout']);
$r->post('/portal/closet/devices/{id}/checkout', [PortalClosetController::class, 'closetCheckoutDevice']);
$r->post('/portal/closet/checkouts/{id}/checkin', [PortalClosetController::class, 'closetCheckin']);
$r->post('/portal/closet/request', [PortalClosetController::class, 'closetRequest']);
$r->post('/portal/closet/items', [PortalClosetController::class, 'closetAdd']); // 2.15.1: clients keep their closet up to date too
$r->get('/portal/closet/items/{id}', [PortalClosetController::class, 'closetItem']);
$r->post('/portal/closet/items/{id}', [PortalClosetController::class, 'closetUpdate']);
$r->get('/portal/devices', [PortalController::class, 'devices']);
$r->get('/portal/compliance', [PortalController::class, 'compliance']);
$r->get('/portal/compliance/{id}', [PortalController::class, 'complianceFramework']);
$r->get('/portal/compliance-reviews/{id}', [PortalController::class, 'complianceReview']); // 2.60.0
$r->get('/portal/compliance/{id}/report', [PortalController::class, 'complianceReport']); // 2.33.0
$r->get('/portal/documents', [PortalController::class, 'documents']);
$r->get('/portal/documents/{id}', [PortalController::class, 'document']);
$r->get('/portal/documents/{id}/file', [PortalController::class, 'documentFile']); // 2.20.0
$r->get('/portal/documents/{id}/signed/{rid}', [PortalController::class, 'signedCopy']); // 2.34.0
$r->get('/portal/contacts', [PortalController::class, 'contacts']);
$r->get('/portal/requests', [PortalController::class, 'requests']);
$r->post('/portal/requests/{kind:str}', [PortalController::class, 'requestSubmit']);
$r->post('/portal/suggest/{kind:str}', [PortalController::class, 'suggest']);
$r->post('/portal/suggestions/{id}/withdraw', [PortalController::class, 'withdraw']);
$r->get('/portal/meetings', [PortalController::class, 'meetings']);
$r->get('/portal/report/{kind:str}', [PortalController::class, 'report']);
$r->get('/portal/logo', [PortalController::class, 'logo']);
$r->get('/portal/vcio-photo', [PortalController::class, 'vcioPhoto']);
$r->get('/portal/account', [PortalController::class, 'account']);
$r->post('/portal/account/password', [PortalController::class, 'password']);
$r->post('/portal/account/2fa', [PortalController::class, 'twoFactorSetup']);
$r->post('/portal/account/remembered', [PortalController::class, 'remembered']);

return $r;
