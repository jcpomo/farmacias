<?php

declare(strict_types=1);

use App\Http\Controllers\AccountController;
use App\Http\Controllers\AuditLogController;
use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\Auth\PasswordController;
use App\Http\Controllers\Auth\TwoFactorChallengeController;
use App\Http\Controllers\Auth\TwoFactorController;
use App\Http\Controllers\Billing\BillingController;
use App\Http\Controllers\Billing\StripeWebhookController;
use App\Http\Controllers\Centers\CenterAvatarController;
use App\Http\Controllers\Centers\CenterController;
use App\Http\Controllers\Centers\CenterInvitationController;
use App\Http\Controllers\Centers\CenterLocationController;
use App\Http\Controllers\Centers\CenterOptionsController;
use App\Http\Controllers\Centers\CenterReportController;
use App\Http\Controllers\Centers\CenterTechnicianController;
use App\Http\Controllers\ClientErrorController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\Files\CenterFileController;
use App\Http\Controllers\Files\FileController;
use App\Http\Controllers\Files\PharmacyFileController;
use App\Http\Controllers\Files\UserFileController;
use App\Http\Controllers\GeocodeController;
use App\Http\Controllers\Incidents\IncidentActionController;
use App\Http\Controllers\Incidents\IncidentAttachmentController;
use App\Http\Controllers\Incidents\IncidentCommentController;
use App\Http\Controllers\Incidents\IncidentController;
use App\Http\Controllers\Incidents\MentionCandidatesController;
use App\Http\Controllers\Notifications\NotificationController;
use App\Http\Controllers\Notifications\NotificationPreferencesController;
use App\Http\Controllers\PermissionController;
use App\Http\Controllers\PharmacyController;
use App\Http\Controllers\Platform\DemoRequestController as PlatformDemoRequestController;
use App\Http\Controllers\Platform\ErrorReportController as PlatformErrorReportController;
use App\Http\Controllers\Platform\TenantBillingController;
use App\Http\Controllers\Platform\TenantController as PlatformTenantController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\Public\DemoRequestController as PublicDemoRequestController;
use App\Http\Controllers\Public\PricingController;
use App\Http\Controllers\Public\PublicCenterInvitationController;
use App\Http\Controllers\Public\SignupController;
use App\Http\Controllers\RoleController;
use App\Http\Controllers\Shipments\DriverCandidatesController;
use App\Http\Controllers\Shipments\ShipmentActionController;
use App\Http\Controllers\Shipments\ShipmentController;
use App\Http\Controllers\Shipments\ShipmentEvidenceController;
use App\Http\Controllers\Shipments\ShipmentPdfController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\UserTwoFactorController;
use App\Http\Middleware\EnsureTenantActive;
use App\Http\Middleware\ResolveCenterInvitation;
use App\Models\Center;
use App\Models\CenterInvitation;
use App\Models\Incident;
use App\Models\Pharmacy;
use App\Models\Role;
use App\Models\Shipment;
use App\Models\User;
use Illuminate\Support\Facades\Route;

Route::get('/health', fn () => response()->json(['data' => ['status' => 'ok']]));

// Errores de la web (hito 8, §3.3): pública; con un token de Sanctum válido toma el usuario y el cliente.
Route::post('/client-errors', ClientErrorController::class)->middleware('throttle:client-errors');

Route::prefix('auth')->group(function (): void {
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');
    Route::post('/two-factor', [TwoFactorChallengeController::class, 'store'])->middleware('throttle:two-factor');
    Route::post('/forgot-password', [PasswordController::class, 'forgot'])->middleware('throttle:password');
    Route::post('/reset-password', [PasswordController::class, 'reset'])->middleware('throttle:password');

    Route::middleware('auth:sanctum')->group(function (): void {
        Route::get('/me', [AuthController::class, 'me']);
        Route::post('/logout', [AuthController::class, 'logout']);
    });
});

// Verificación en dos pasos de la propia cuenta (hito 7, §4.1): también con el token de configuración y para el
// Super-administrador, por eso va fuera de los grupos tenant y platform. EnsureTenantActive = cuenta activa (AccountAccess).
Route::middleware(['auth:sanctum', EnsureTenantActive::class, 'throttle:two-factor-manage'])
    ->prefix('me/two-factor')
    ->controller(TwoFactorController::class)
    ->group(function (): void {
        Route::post('/', 'store');
        Route::post('/confirm', 'confirm');
        Route::post('/recovery-codes', 'recoveryCodes');
        Route::delete('/', 'destroy');
    });

Route::middleware(['auth:sanctum', 'tenant'])->group(function (): void {
    Route::get('/account', AccountController::class);
    Route::get('/me', [ProfileController::class, 'show']);
    Route::put('/me', [ProfileController::class, 'update']);
    Route::put('/me/password', [ProfileController::class, 'updatePassword'])->middleware('throttle:password');
    Route::post('/me/avatar', [ProfileController::class, 'storeAvatar']);
    Route::delete('/me/avatar', [ProfileController::class, 'destroyAvatar']);

    Route::get('/dashboard', DashboardController::class)->can('dashboard.view');

    Route::get('/pharmacies', [PharmacyController::class, 'index'])->can('viewAny', Pharmacy::class);
    Route::post('/pharmacies', [PharmacyController::class, 'store'])->can('create', Pharmacy::class);
    Route::get('/pharmacies/{pharmacy}', [PharmacyController::class, 'show'])->can('view', 'pharmacy');
    Route::put('/pharmacies/{pharmacy}', [PharmacyController::class, 'update'])->can('update', 'pharmacy');
    Route::delete('/pharmacies/{pharmacy}', [PharmacyController::class, 'destroy'])->can('delete', 'pharmacy');

    Route::get('/pharmacies/{pharmacy}/files', [PharmacyFileController::class, 'index'])->can('view', 'pharmacy');
    Route::post('/pharmacies/{pharmacy}/files', [PharmacyFileController::class, 'store'])->can('update', 'pharmacy');
    Route::get('/pharmacies/{pharmacy}/centers', [CenterController::class, 'forPharmacy'])
        ->can('view', 'pharmacy')
        ->can('viewAny', Center::class);
    Route::get('/files/{file}/url', [FileController::class, 'url'])->can('view', 'file');
    Route::delete('/files/{file}', [FileController::class, 'destroy'])->can('delete', 'file');

    Route::get('/users', [UserController::class, 'index'])->can('viewAny', User::class);
    Route::post('/users', [UserController::class, 'store'])->can('create', User::class);
    Route::get('/users/{user}', [UserController::class, 'show'])->can('view', 'user');
    Route::put('/users/{user}', [UserController::class, 'update'])->can('update', 'user');
    Route::delete('/users/{user}', [UserController::class, 'destroy'])->can('delete', 'user');
    Route::post('/users/{user}/activate', [UserController::class, 'activate'])->can('update', 'user');
    Route::post('/users/{user}/deactivate', [UserController::class, 'deactivate'])->can('update', 'user');
    Route::post('/users/{user}/resend-invite', [UserController::class, 'resendInvite'])->can('update', 'user');
    Route::delete('/users/{user}/two-factor', [UserTwoFactorController::class, 'destroy'])->can('resetTwoFactor', 'user');
    Route::get('/users/{user}/files', [UserFileController::class, 'index'])->can('viewFiles', 'user');
    Route::post('/users/{user}/files', [UserFileController::class, 'store'])->can('update', 'user');
    Route::get('/roles', [RoleController::class, 'index'])->can('viewAny', Role::class);
    Route::post('/roles', [RoleController::class, 'store'])->can('create', Role::class);
    Route::get('/roles/{role}', [RoleController::class, 'show'])->can('view', 'role');
    Route::put('/roles/{role}', [RoleController::class, 'update'])->can('update', 'role');
    Route::delete('/roles/{role}', [RoleController::class, 'destroy'])->can('delete', 'role');
    Route::get('/permissions', PermissionController::class)->can('roles.manage');

    Route::get('/centers', [CenterController::class, 'index'])->can('viewAny', Center::class);
    Route::get('/centers/options', CenterOptionsController::class)->can('viewAny', Center::class);
    Route::post('/centers', [CenterController::class, 'store'])->can('create', Center::class);
    Route::get('/centers/{center}', [CenterController::class, 'show'])->can('view', 'center');
    Route::put('/centers/{center}/steps/{step}', [CenterController::class, 'updateStep'])->where('step', '[1-7]')->can('update', 'center');
    Route::delete('/centers/{center}', [CenterController::class, 'destroy'])->can('delete', 'center');
    Route::put('/centers/{center}/technicians', [CenterTechnicianController::class, 'update'])->can('update', 'center');
    Route::get('/centers/{center}/files', [CenterFileController::class, 'index'])->can('view', 'center');
    Route::post('/centers/{center}/files', [CenterFileController::class, 'store'])->can('manageDocuments', 'center');
    Route::post('/centers/{center}/avatar', [CenterAvatarController::class, 'store'])->can('update', 'center');
    Route::delete('/centers/{center}/avatar', [CenterAvatarController::class, 'destroy'])->can('update', 'center');
    Route::put('/centers/{center}/location', [CenterLocationController::class, 'update'])->can('update', 'center');
    Route::get('/centers/{center}/report', CenterReportController::class)->can('downloadReport', 'center');
    Route::get('/geocode', GeocodeController::class)->middleware('throttle:30,1')->can('centers.update');
    Route::post('/centers/{center}/restore', [CenterController::class, 'restore'])->withTrashed()->can('restore', 'center');
    Route::get('/center-invitations', [CenterInvitationController::class, 'index'])->can('viewAny', CenterInvitation::class);
    Route::post('/center-invitations', [CenterInvitationController::class, 'store'])
        ->can('create', CenterInvitation::class)->middleware('throttle:center-invitations-create');
    Route::delete('/center-invitations/{centerInvitation}', [CenterInvitationController::class, 'destroy'])
        ->can('delete', 'centerInvitation');
    Route::post('/center-invitations/{centerInvitation}/resend', [CenterInvitationController::class, 'resend'])
        ->can('resend', 'centerInvitation')->middleware('throttle:center-invitations-create');
    Route::get('/shipments', [ShipmentController::class, 'index'])->can('viewAny', Shipment::class);
    Route::get('/shipments/driver-candidates', DriverCandidatesController::class)->can('assignDriver', Shipment::class);
    Route::post('/shipments', [ShipmentController::class, 'store'])->can('create', Shipment::class);
    Route::get('/shipments/{shipment}', [ShipmentController::class, 'show'])->withTrashed()->can('view', 'shipment');
    Route::put('/shipments/{shipment}', [ShipmentController::class, 'update'])->can('update', 'shipment');
    Route::delete('/shipments/{shipment}', [ShipmentController::class, 'destroy'])->can('delete', 'shipment');
    Route::post('/shipments/{shipment}/restore', [ShipmentController::class, 'restore'])->withTrashed()->can('restore', 'shipment');
    Route::delete('/shipments/{shipment}/force', [ShipmentController::class, 'forceDestroy'])->withTrashed()->can('forceDelete', 'shipment');
    Route::post('/shipments/{shipment}/publish', [ShipmentActionController::class, 'publish'])->can('publish', 'shipment');
    Route::post('/shipments/{shipment}/depart', [ShipmentActionController::class, 'depart'])->can('depart', 'shipment');
    Route::post('/shipments/{shipment}/deliver', [ShipmentActionController::class, 'deliver'])->can('deliver', 'shipment');
    Route::post('/shipments/{shipment}/fail', [ShipmentActionController::class, 'fail'])->can('fail', 'shipment');
    Route::post('/shipments/{shipment}/return', [ShipmentActionController::class, 'registerReturn'])->can('registerReturn', 'shipment');
    Route::post('/shipments/{shipment}/cancel', [ShipmentActionController::class, 'cancel'])->can('cancel', 'shipment');
    Route::post('/shipments/{shipment}/temperature-logs', [ShipmentEvidenceController::class, 'temperature'])->can('addTemperature', 'shipment');
    Route::post('/shipments/{shipment}/photos', [ShipmentEvidenceController::class, 'photo'])->can('addPhoto', 'shipment');
    Route::get('/shipments/{shipment}/pdf', ShipmentPdfController::class)->withTrashed()->can('downloadPdf', 'shipment');
    Route::get('/incidents', [IncidentController::class, 'index'])->can('viewAny', Incident::class);
    Route::get('/incidents/mention-candidates', MentionCandidatesController::class)->can('viewAny', Incident::class);
    Route::post('/incidents', [IncidentController::class, 'store'])->can('create', Incident::class);
    Route::get('/incidents/{incident}', [IncidentController::class, 'show'])->can('view', 'incident');
    Route::put('/incidents/{incident}', [IncidentController::class, 'update'])->can('update', 'incident');
    Route::delete('/incidents/{incident}', [IncidentController::class, 'destroy'])->can('delete', 'incident');
    Route::post('/incidents/{incident}/start', [IncidentActionController::class, 'start'])->can('start', 'incident');
    Route::post('/incidents/{incident}/resolve', [IncidentActionController::class, 'resolve'])->can('resolve', 'incident');
    Route::post('/incidents/{incident}/reopen', [IncidentActionController::class, 'reopen'])->can('reopen', 'incident');
    Route::post('/incidents/{incident}/comments', [IncidentCommentController::class, 'store'])->can('comment', 'incident');
    // scopeBindings: el comentario se busca en $incident->comments() (de esa incidencia y de tipo comment; si no, 404).
    Route::put('/incidents/{incident}/comments/{comment}', [IncidentCommentController::class, 'update'])
        ->scopeBindings()->can('updateComment', ['incident', 'comment']);
    Route::delete('/incidents/{incident}/comments/{comment}', [IncidentCommentController::class, 'destroy'])
        ->scopeBindings()->can('deleteComment', ['incident', 'comment']);
    Route::post('/incidents/{incident}/attachments', [IncidentAttachmentController::class, 'store'])->can('addAttachments', 'incident');
    Route::get('/audit-logs', [AuditLogController::class, 'index'])->can('audit.view');
    Route::get('/audit-logs/actors', [AuditLogController::class, 'actors'])->can('audit.view');
});

Route::middleware(['auth:sanctum', 'tenant.billing', 'can:billing.manage'])->prefix('billing')->group(function (): void {
    Route::get('/', [BillingController::class, 'show']);
    Route::post('/checkout', [BillingController::class, 'checkout']);
    Route::put('/plan', [BillingController::class, 'updatePlan']);
    Route::post('/portal', [BillingController::class, 'portal']);
});

// Avisos (hito 6A, §4.2): sin exigir suscripción, para que el Titular lea el de cuenta bloqueada. Cada usuario, solo los suyos.
Route::middleware(['auth:sanctum', 'tenant.billing'])->group(function (): void {
    Route::get('/notifications', [NotificationController::class, 'index']);
    Route::get('/notifications/unread-count', [NotificationController::class, 'unreadCount']);
    Route::post('/notifications/read-all', [NotificationController::class, 'readAll']);
    Route::post('/notifications/{notification}/read', [NotificationController::class, 'read'])->whereUuid('notification');
    Route::delete('/notifications/{notification}', [NotificationController::class, 'destroy'])->whereUuid('notification');
    Route::get('/me/notification-preferences', [NotificationPreferencesController::class, 'show']);
    Route::put('/me/notification-preferences', [NotificationPreferencesController::class, 'update']);
});

Route::post('/stripe/webhook', [StripeWebhookController::class, 'handleWebhook']);

Route::get('/public/pricing', PricingController::class)->middleware('throttle:60,1');
Route::post('/public/demo-requests', [PublicDemoRequestController::class, 'store'])->middleware(['throttle:demo', 'captcha']);
Route::post('/public/signup', [SignupController::class, 'store'])->middleware(['throttle:signup', 'captcha']);

Route::middleware(['throttle:center-invitation', ResolveCenterInvitation::class])
    ->prefix('public/center-invitations')
    ->controller(PublicCenterInvitationController::class)
    ->group(function (): void {
        Route::get('/{token}', 'show')->where('token', '[A-Za-z0-9]{64}');
        Route::post('/{token}', 'store')->where('token', '[A-Za-z0-9]{64}')->middleware('captcha');
    });

Route::middleware(['auth:sanctum', 'platform'])->prefix('platform')->group(function (): void {
    Route::get('/demo-requests', [PlatformDemoRequestController::class, 'index']);
    Route::get('/demo-requests/{demoRequest}', [PlatformDemoRequestController::class, 'show']);
    Route::patch('/demo-requests/{demoRequest}', [PlatformDemoRequestController::class, 'update']);

    Route::get('/error-reports', [PlatformErrorReportController::class, 'index']);
    Route::get('/error-reports/{errorReport}', [PlatformErrorReportController::class, 'show']);
    Route::patch('/error-reports/{errorReport}', [PlatformErrorReportController::class, 'update']);

    Route::get('/tenants', [PlatformTenantController::class, 'index']);
    Route::post('/tenants', [PlatformTenantController::class, 'store']);
    Route::get('/tenants/{tenant}', [PlatformTenantController::class, 'show']);
    Route::patch('/tenants/{tenant}', [PlatformTenantController::class, 'update']);
    Route::post('/tenants/{tenant}/suspend', [PlatformTenantController::class, 'suspend']);
    Route::post('/tenants/{tenant}/reactivate', [PlatformTenantController::class, 'reactivate']);
    Route::post('/tenants/{tenant}/cancel', [PlatformTenantController::class, 'cancel']);

    Route::prefix('/tenants/{tenant}/billing')->controller(TenantBillingController::class)->group(function (): void {
        Route::post('/extend-trial', 'extendTrial');
        Route::post('/complimentary', 'complimentary');
        Route::post('/restart-trial', 'restartTrial');
        Route::put('/limits', 'limits');
        Route::post('/postpone-purge', 'postponePurge');
        Route::post('/purge', 'purge');
    });
});
