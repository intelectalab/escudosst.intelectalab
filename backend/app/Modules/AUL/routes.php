<?php

use App\Modules\AUL\AulAdminController;
use App\Modules\AUL\AulController;
use App\Modules\AUL\AulReportsController;
use App\Modules\AUL\AulToolsController;
use App\Modules\AUL\AulWorkController;
use App\Modules\AUL\Forum\ForumAdminController;
use App\Modules\AUL\Forum\ForumController;
use App\Modules\AUL\ModuleSettingsController;
use App\Modules\AUL\MoodleController;
use App\Modules\AUL\ParticipantImport;
use App\Modules\AUL\QuestionImport;
use App\Modules\AUL\RecommendationOptOut;
use App\Modules\AUL\Scorm\ContentController;
use App\Modules\AUL\Scorm\PackageLibrary;
use App\Modules\AUL\Scorm\RemoteController;
use App\Modules\AUL\Scorm\StatementsController;
use App\Modules\AUL\Scorm\TrackingController;
use App\Modules\AUL\Video\VideoLibrary;
use App\Modules\AUL\VtaBillingController;
use App\Modules\AUL\VtaCampaignController;
use App\Modules\AUL\VtaCatalogController;
use App\Modules\AUL\VtaController;
use App\Modules\AUL\VtaConversionController;
use App\Modules\AUL\VtaExtrasController;
use App\Modules\AUL\VtaPaymentController;
use App\Modules\AUL\VtaPortalController;
use App\Modules\AUL\VtaReportsController;
use App\Modules\AUL\VtaSalesController;
use Illuminate\Support\Facades\Route;

// Contenido de los paquetes SCORM: solo responde en el dominio aislado (IsolateContentDomain) y sin sesión. Un paquete pide cientos de archivos.
Route::prefix('public/scorm')->controller(ContentController::class)->middleware('throttle:3000,1')->group(function () {
    Route::get('ping', 'ping');
    // Paquetes cmi5, xAPI y AICC: guardan su avance aquí, con el permiso que llevan en la dirección (ESC-AUL-T06).
    Route::match(['get', 'post', 'put', 'delete'], '{token}/_xapi/{run}/{resource}', [RemoteController::class, 'xapi'])->where(['token' => '[A-Za-z0-9_\-]+\.[A-Za-z0-9_\-]+', 'run' => '[A-Za-z0-9_\-]+\.[A-Za-z0-9_\-]+', 'resource' => '[a-z/]+']);
    Route::post('{token}/_aicc/{run}', [RemoteController::class, 'aicc'])->where(['token' => '[A-Za-z0-9_\-]+\.[A-Za-z0-9_\-]+', 'run' => '[A-Za-z0-9_\-]+\.[A-Za-z0-9_\-]+']);
    Route::get('{token}/{path}', 'show')->where(['token' => '[A-Za-z0-9_\-]+\.[A-Za-z0-9_\-]+', 'path' => '.+']);
});

// Venta de cursos (VTA): pedido y cobro (simulado en modo de prueba hasta configurar la pasarela).
Route::middleware(['auth:sanctum', 'company', 'module:VTA'])->prefix('vta')->group(function () {
    Route::post('sell', [VtaController::class, 'sell']);
    Route::post('orders/{id}/pay', [VtaController::class, 'pay'])->whereUuid('id');
    Route::post('orders/{id}/refund', [VtaSalesController::class, 'refund'])->whereUuid('id');
    Route::get('orders/{id}/refund-request', [VtaSalesController::class, 'refundRequest'])->whereUuid('id');
    Route::post('refund-requests/{id}/confirm', [VtaSalesController::class, 'confirmRefund'])->whereUuid('id');
    Route::post('refund-requests/{id}/reject', [VtaSalesController::class, 'rejectRefund'])->whereUuid('id');
    Route::get('licenses/{id}/assignments', [VtaSalesController::class, 'assignments'])->whereUuid('id');
    Route::post('licenses/{id}/assignments', [VtaSalesController::class, 'assign'])->whereUuid('id')->middleware('throttle:60,1');
    // SCR-VTA-19: asignar cupos importando un Excel (plantilla, revisión y guardado).
    Route::get('licenses/{id}/assignments/template.xlsx', [VtaSalesController::class, 'assignTemplate'])->whereUuid('id');
    Route::post('licenses/{id}/assignments/import', [VtaSalesController::class, 'assignImport'])->whereUuid('id')->middleware('throttle:20,1');
    Route::post('license-assignments/{id}/release', [VtaSalesController::class, 'release'])->whereUuid('id');
    Route::get('dashboard', [VtaSalesController::class, 'dashboard']);
    Route::get('reports.xlsx', [VtaSalesController::class, 'report']);
    // M-VTA §11: conversión de recomendaciones y campañas en ventas (por pedido, campaña y empresa compradora).
    Route::get('conversion', [VtaConversionController::class, 'show']);
    Route::get('conversion.xlsx', [VtaConversionController::class, 'xlsx']);
    Route::post('campaigns', [VtaCampaignController::class, 'store'])->middleware('throttle:10,1');
    Route::get('portal', [VtaPortalController::class, 'show']);
    Route::put('portal/consents', [VtaPortalController::class, 'consents'])->middleware('throttle:20,1');
    Route::post('portal/recommendations/{id}', [VtaPortalController::class, 'recommendation'])->whereUuid('id')->middleware('throttle:60,1');
    // M-VTA §11 cupos por empresa compradora; SCR-VTA-09 datos del participante para ARCO; RN-VTA-19 ARCO desde el portal.
    Route::get('seats.xlsx', [VtaReportsController::class, 'seats']);
    Route::get('learners/{id}/export.xlsx', [VtaReportsController::class, 'learnerExport'])->whereUuid('id');
    Route::get('portal/arco', [VtaReportsController::class, 'arcoIndex']);
    Route::post('portal/arco', [VtaReportsController::class, 'arcoStore'])->middleware('throttle:10,1');
    Route::get('portal/my-data.xlsx', [VtaReportsController::class, 'myData']);
    // SCR-VTA-03 vista previa pública, SCR-VTA-13 recomendados en el catálogo, RN-VTA-13 reintento de la entrega.
    Route::get('offers/{id}/preview-link', [VtaExtrasController::class, 'previewLink'])->whereUuid('id');
    Route::get('catalog/recommended', [VtaExtrasController::class, 'recommended']);
    Route::post('orders/{id}/retry-delivery', [VtaExtrasController::class, 'retryDelivery'])->whereUuid('id')->middleware('throttle:20,1');
    Route::get('catalog', [VtaCatalogController::class, 'link']);
    Route::put('catalog', [VtaCatalogController::class, 'setSlug']);
});

// Webhook de la pasarela de pagos de cada empresa (RN-VTA-06/07): público, verifica la firma con el secreto de esa pasarela.
Route::middleware('throttle:600,1')->post('webhooks/payments/{gateway}', [VtaPaymentController::class, 'webhook']);

// Pasarela (SCR-VTA-10), comprobantes de la empresa vendedora (SCR-VTA-11) y reportes de conciliación y reembolsos (SCR-VTA-20).
Route::middleware(['auth:sanctum', 'company', 'module:VTA'])->prefix('vta')->controller(VtaBillingController::class)->group(function () {
    Route::get('gateway', 'gateway');
    Route::put('gateway', 'saveGateway');
    Route::post('gateway/test', 'testGateway')->middleware('throttle:10,1');
    Route::get('einvoice', 'einvoice');
    Route::post('einvoice/series', 'saveSeries');
    Route::put('einvoice/account', 'saveAccount');
    Route::put('einvoice/series/{id}', 'updateSeries')->whereUuid('id');
    Route::post('orders/{id}/sales-document', 'issue')->whereUuid('id')->middleware('throttle:30,1');
    Route::post('sales-documents/manual', 'manual')->middleware('throttle:30,1');
    Route::post('sales-documents/{id}/files', 'upload')->whereUuid('id')->middleware('throttle:30,1');
    Route::post('sales-documents/{id}/retry', 'retry')->whereUuid('id')->middleware('throttle:30,1');
    Route::post('sales-documents/{id}/status', 'refresh')->whereUuid('id')->middleware('throttle:30,1');
    Route::get('sales-documents/{id}/download/{kind}', 'download')->whereUuid('id')->whereIn('kind', ['pdf', 'xml', 'cdr']);
    Route::get('reconciliation.xlsx', 'reconciliation');
    Route::get('refunds.xlsx', 'refunds');
});

// Catálogo público de cursos de la empresa (sin sesión): lectura y solicitud de compra con límite de uso por IP (RN-VTA-24).
Route::prefix('public/courses/{catalog}')->where(['catalog' => '[A-Za-z0-9-]{3,60}', 'offer' => '[a-z0-9-]{1,120}'])->group(function () {
    Route::middleware('throttle:web-read')->get('/', [VtaCatalogController::class, 'index']);
    Route::middleware('throttle:web-read')->get('{offer}', [VtaCatalogController::class, 'show']);
    Route::middleware('throttle:web-read')->get('{offer}/image', [VtaCatalogController::class, 'image']);
    Route::middleware(['throttle:web-forms', 'captcha'])->post('cart', [VtaCatalogController::class, 'cart']);
    Route::middleware(['throttle:web-forms', 'captcha'])->post('{offer}/order', [VtaCatalogController::class, 'order']);
    // SCR-VTA-16/17: pagar en línea el pedido y ver su resultado (pagado, pendiente de confirmación o rechazado).
    Route::middleware('throttle:web-read')->get('orders/{number}', [VtaPaymentController::class, 'status'])->where('number', 'PED-[0-9]{4}-[0-9]{5,}');
    Route::middleware(['throttle:web-forms', 'captcha'])->post('orders/{number}/pay', [VtaPaymentController::class, 'pay'])->where('number', 'PED-[0-9]{4}-[0-9]{5,}');
    Route::middleware('throttle:web-forms')->post('orders/{number}/simulate', [VtaPaymentController::class, 'simulate'])->where('number', 'PED-[0-9]{4}-[0-9]{5,}');
});

// Baja de las recomendaciones de cursos desde el enlace del correo o WhatsApp (M-AUL RN-AUL-29/30), sin sesión.
Route::prefix('public/recommendations/unsubscribe/{token}')->where(['token' => '[A-Za-z0-9_-]{40,120}\.[0-9a-f]{32}'])->group(function () {
    Route::middleware('throttle:web-read')->get('/', [RecommendationOptOut::class, 'show']);
    Route::middleware('throttle:web-forms')->post('/', [RecommendationOptOut::class, 'store']);
});

// Aula virtual para quien aprende: mis cursos, lecciones, examen; y alternativas de las preguntas.
Route::middleware(['auth:sanctum', 'company', 'module:AUL'])->prefix('aul')->group(function () {
    Route::get('my', [AulController::class, 'my']);
    Route::get('my/recommendations', [AulController::class, 'myRecommendations']);
    Route::post('my/recommendations/{id}/enroll', [AulController::class, 'enrollFromRecommendation'])->whereUuid('id')->middleware('throttle:20,1');
    Route::post('my/recommendations/{id}/dismiss', [AulController::class, 'dismissRecommendation'])->whereUuid('id')->middleware('throttle:20,1');
    Route::post('enrollments/{id}/commitment', [AulController::class, 'commitment'])->whereUuid('id')->middleware('throttle:20,1');
    Route::get('enrollments/{id}', [AulController::class, 'show'])->whereUuid('id');
    Route::post('enrollments/{id}/lessons/{lesson}/done', [AulController::class, 'done'])->whereUuid(['id', 'lesson']);
    Route::get('enrollments/{id}/lessons/{lesson}/video', [AulController::class, 'video'])->whereUuid(['id', 'lesson'])->middleware('throttle:60,1');
    Route::get('enrollments/{id}/lessons/{lesson}/video/download', [AulController::class, 'videoDownload'])->whereUuid(['id', 'lesson'])->middleware('throttle:20,1');
    Route::post('enrollments/{id}/lessons/{lesson}/scorm/launch', [AulController::class, 'scormLaunch'])->whereUuid(['id', 'lesson'])->middleware('throttle:30,1');
    Route::post('enrollments/{id}/lessons/{lesson}/scorm/commit', [AulController::class, 'scormCommit'])->whereUuid(['id', 'lesson'])->middleware('throttle:120,1');
    Route::post('enrollments/{id}/lessons/{lesson}/attempts', [AulController::class, 'startAttempt'])->whereUuid(['id', 'lesson'])->middleware('throttle:20,1');
    Route::put('enrollments/{id}/attempts/{attempt}', [AulController::class, 'saveAnswers'])->whereUuid(['id', 'attempt'])->middleware('throttle:120,1');
    Route::post('enrollments/{id}/lessons/{lesson}/exam', [AulController::class, 'exam'])->whereUuid(['id', 'lesson'])->middleware('throttle:20,1');
    Route::post('enrollments/{id}/heartbeat', [AulController::class, 'heartbeat'])->whereUuid('id')->middleware('throttle:120,1');
    Route::put('questions/{id}/options', [AulController::class, 'options'])->whereUuid('id');
});

// Foros del curso: participar, atender y moderar (SCR-AUL-28 a 30). Quién entra a cada foro lo decide ForumAccess (RN-AUL-54).
Route::middleware(['auth:sanctum', 'company', 'module:AUL'])->prefix('aul/forums')->controller(ForumController::class)->group(function () {
    Route::get('mine', 'mine')->middleware('permission:aul.course_forums.read');
    Route::get('threads/{id}', 'thread')->whereUuid('id')->middleware('permission:aul.forum_threads.read');
    Route::post('threads/{id}/posts', 'reply')->whereUuid('id')->middleware(['permission:aul.forum_posts.create', 'throttle:20,1']);
    Route::post('threads/{id}/state', 'state')->whereUuid('id')->middleware('permission:aul.forum_threads.close');
    Route::put('posts/{id}', 'edit')->whereUuid('id')->middleware(['permission:aul.forum_posts.update', 'throttle:20,1']);
    Route::post('posts/{id}/report', 'report')->whereUuid('id')->middleware(['permission:aul.forum_reports.create', 'throttle:20,1']);
    Route::post('posts/{id}/answer', 'answer')->whereUuid('id')->middleware('permission:aul.forum_posts.update');
    Route::post('posts/{id}/moderate', 'moderate')->whereUuid('id')->middleware('permission:aul.forum_posts.approve');
    Route::post('posts/{id}/redact', 'redact')->whereUuid('id')->middleware('permission:aul.forum_posts.approve');
    Route::get('{id}', 'show')->whereUuid('id')->middleware('permission:aul.course_forums.read');
    Route::post('{id}/threads', 'openThread')->whereUuid('id')->middleware(['permission:aul.forum_threads.create', 'throttle:10,1']);
    Route::put('{id}/subscription', 'subscribe')->whereUuid('id')->middleware('permission:aul.forum_subscriptions.create');
});

// Gestión de foros (SCR-AUL-27 y 29) y biblioteca de paquetes SCORM (SCR-AUL-23).
Route::middleware(['auth:sanctum', 'company', 'module:AUL'])->prefix('aul/admin')->group(function () {
    Route::controller(ForumAdminController::class)->group(function () {
        Route::get('forums', 'index')->middleware('permission:aul.course_forums.read');
        Route::get('forums/unanswered', 'unanswered')->middleware('permission:aul.forum_threads.read');
        Route::get('forums/moderation', 'moderation')->middleware('permission:aul.forum_reports.read');
        Route::post('courses/{id}/forums', 'store')->whereUuid('id')->middleware('permission:aul.course_forums.create');
        Route::put('forums/{id}', 'update')->whereUuid('id')->middleware('permission:aul.course_forums.update');
        Route::post('forums/{id}/status', 'status')->whereUuid('id')->middleware('permission:aul.course_forums.close');
        Route::delete('forums/{id}', 'destroy')->whereUuid('id')->middleware('permission:aul.course_forums.delete');
        Route::get('reports/forums', 'activity')->middleware('permission:aul.forum_posts.export');
        Route::get('reports/forums.xlsx', 'activityXlsx')->middleware('permission:aul.forum_posts.export');
    });
    Route::controller(PackageLibrary::class)->prefix('scorm')->group(function () {
        Route::get('/', 'index')->middleware('permission:aul.scorm_packages.read');
        Route::post('/', 'store')->middleware(['permission:aul.scorm_packages.create', 'throttle:20,1']);
        Route::put('{id}', 'update')->whereUuid('id')->middleware('permission:aul.scorm_packages.update');
        Route::post('{id}/archive', 'archive')->whereUuid('id')->middleware('permission:aul.scorm_packages.update');
        Route::delete('{id}', 'destroy')->whereUuid('id')->middleware('permission:aul.scorm_packages.delete');
    });
    // SCR-AUL-24: probar un paquete y seguir su ejecución.
    // Declaraciones xAPI (SCR-AUL-25) y conexión con el LRS de la empresa (SCR-AUL-26).
    Route::controller(StatementsController::class)->group(function () {
        Route::get('xapi', 'index')->middleware('permission:aul.xapi_statements.read');
        Route::get('xapi/export.xlsx', 'export')->middleware(['permission:aul.xapi_statements.export', 'throttle:20,1']);
        Route::get('lrs', 'lrs')->middleware('permission:aul.lms_connections.read');
        Route::put('lrs', 'saveLrs')->middleware('permission:aul.lms_connections.update');
        Route::post('lrs/test', 'testLrs')->middleware(['permission:aul.lms_connections.verify', 'throttle:10,1']);
        Route::post('lrs/forward', 'forward')->middleware(['permission:aul.lms_connections.sync', 'throttle:10,1']);
    });
    Route::controller(TrackingController::class)->prefix('scorm')->group(function () {
        Route::post('{id}/preview', 'preview')->whereUuid('id')->middleware(['permission:aul.scorm_packages.read', 'throttle:30,1']);
        Route::get('{id}/tracking', 'index')->whereUuid('id')->middleware('permission:aul.scorm_tracking.read');
        Route::get('{id}/tracking.xlsx', 'xlsx')->whereUuid('id')->middleware(['permission:aul.scorm_tracking.read', 'throttle:30,1']);
        Route::post('tracking/{enrollment}/{lesson}/reset', 'reset')->whereUuid(['enrollment', 'lesson'])->middleware(['permission:aul.scorm_tracking.update', 'throttle:30,1']);
    });
    // SCR-AUL-20 a 22: cuenta de video de la empresa, biblioteca y minutos vistos.
    Route::controller(VideoLibrary::class)->prefix('video')->group(function () {
        Route::get('/', 'index')->middleware('permission:aul.media_assets.read');
        Route::get('usage', 'usage')->middleware('permission:aul.media_assets.read');
        Route::post('connections', 'connect')->middleware(['permission:aul.media_connections.create', 'throttle:20,1']);
        Route::put('connections/{id}', 'updateConnection')->whereUuid('id')->middleware(['permission:aul.media_connections.update', 'throttle:20,1']);
        Route::post('connections/{id}/test', 'test')->whereUuid('id')->middleware(['permission:aul.media_connections.verify', 'throttle:10,1']);
        Route::post('connections/{id}/default', 'makeDefault')->whereUuid('id')->middleware('permission:aul.media_connections.update');
        Route::post('connections/{id}/toggle', 'toggle')->whereUuid('id')->middleware('permission:aul.media_connections.update');
        Route::delete('connections/{id}', 'disconnect')->whereUuid('id')->middleware('permission:aul.media_connections.delete');
        Route::post('assets', 'createAsset')->middleware(['permission:aul.media_assets.create', 'throttle:20,1']);
        Route::post('assets/{id}/uploaded', 'uploaded')->whereUuid('id')->middleware(['permission:aul.media_assets.create', 'throttle:30,1']);
        Route::post('assets/{id}/refresh', 'refresh')->whereUuid('id')->middleware(['permission:aul.media_assets.read', 'throttle:60,1']);
        Route::get('assets/{id}/playback', 'watch')->whereUuid('id')->middleware(['permission:aul.media_assets.read', 'throttle:60,1']);
        Route::post('assets/{id}/retry', 'retry')->whereUuid('id')->middleware(['permission:aul.media_assets.update', 'throttle:20,1']);
        Route::post('assets/{id}/archive', 'archive')->whereUuid('id')->middleware('permission:aul.media_assets.update');
        Route::put('assets/{id}', 'rename')->whereUuid('id')->middleware('permission:aul.media_assets.update');
        Route::delete('assets/{id}', 'destroy')->whereUuid('id')->middleware('permission:aul.media_assets.delete');
    });
});

// Administración del aula (M-AUL SCR-AUL-01..19): panel, curso por dentro, banco de preguntas, capacitadores y recomendaciones.
Route::middleware(['auth:sanctum', 'company', 'module:AUL'])->prefix('aul/admin')->controller(AulAdminController::class)->group(function () {
    Route::get('overview', 'overview')->middleware('permission:aul.courses.read');
    Route::get('params', 'params')->middleware('permission:aul.courses.read');
    Route::post('courses', 'createCourse')->middleware('permission:aul.courses.create');
    Route::get('courses/{id}', 'course')->whereUuid('id')->middleware('permission:aul.courses.read');
    Route::post('courses/{id}/publish', 'publish')->whereUuid('id')->middleware('permission:aul.courses.publish');
    Route::post('courses/{id}/new-version', 'newVersion')->whereUuid('id')->middleware('permission:aul.courses.create');
    Route::post('courses/{id}/sections', 'addSection')->whereUuid('id')->middleware('permission:aul.course_sections.create');
    Route::post('courses/{id}/lessons', 'addLesson')->whereUuid('id')->middleware('permission:aul.course_lessons.create');
    Route::put('courses/{id}/video', 'videoRules')->whereUuid('id')->middleware('permission:aul.courses.update');
    Route::put('courses/{id}/lessons/{lesson}/package-grade', 'packageGrade')->whereUuid(['id', 'lesson'])->middleware('permission:aul.course_lessons.update');
    Route::put('courses/{id}/order', 'order')->whereUuid('id')->middleware('permission:aul.course_lessons.update');
    Route::get('courses/{id}/participants', 'participants')->whereUuid('id')->middleware('permission:aul.course_enrollments.read');
    Route::post('courses/{id}/enroll', 'enroll')->whereUuid('id')->middleware('permission:aul.course_enrollments.create');
    Route::get('courses/{id}/grades', 'grades')->whereUuid('id')->middleware('permission:aul.quiz_attempts.read');
    Route::get('banks', 'banks')->middleware('permission:aul.question_banks.read');
    Route::get('trainers', 'trainers')->middleware('permission:aul.trainer_permissions.read');
    Route::post('trainers/availability', 'addAvailability')->middleware('permission:aul.trainer_availability.create');
    Route::get('recommendations', 'recommendations')->middleware('permission:aul.course_recommendations.read');
    Route::post('recommendations', 'recommend')->middleware('permission:aul.course_recommendations.create');
    Route::post('recommendations/{id}/approve', 'approve')->whereUuid('id')->middleware('permission:aul.course_recommendations.update');
    Route::post('recommendations/{id}/dismiss', 'dismiss')->whereUuid('id')->middleware('permission:aul.course_recommendations.update');
});

// Herramientas del aula: estadística por pregunta, permanencia, vista previa, extender acceso, reiniciar intentos,
// «Por calificar», escalas de calificación, importación de preguntas y reglas de recomendación.
Route::middleware(['auth:sanctum', 'company', 'module:AUL'])->prefix('aul/admin')->group(function () {
    Route::controller(AulToolsController::class)->group(function () {
        Route::put('lessons/{id}/exam', 'examConfig')->whereUuid('id')->middleware('permission:aul.course_lessons.update');
        Route::get('courses/{id}/exam-stats', 'examStats')->whereUuid('id')->middleware('permission:aul.quiz_attempts.read');
        Route::get('courses/{id}/time', 'timeReport')->whereUuid('id')->middleware('permission:aul.learning_activity_sessions.read');
        Route::get('courses/{id}/preview', 'preview')->whereUuid('id')->middleware('permission:aul.courses.read');
        Route::get('courses/{id}/preview/lessons/{lesson}', 'previewQuestions')->whereUuid(['id', 'lesson'])->middleware('permission:aul.courses.read');
        Route::post('enrollments/{id}/extend', 'extend')->whereUuid('id')->middleware('permission:aul.course_enrollments.update');
        Route::post('enrollments/{id}/reset-attempts', 'resetAttempts')->whereUuid('id')->middleware('permission:aul.quiz_attempts.update');
        Route::get('grading', 'gradingQueue')->middleware('permission:aul.quiz_attempts.update');
        Route::get('attempts/{id}', 'attemptDetail')->whereUuid('id')->middleware('permission:aul.quiz_attempts.update');
        Route::post('attempts/{id}/grade', 'grade')->whereUuid('id')->middleware('permission:aul.quiz_attempts.update');
        Route::post('attempts/{id}/regrade', 'regrade')->whereUuid('id')->middleware('permission:aul.quiz_attempts.update');
        Route::get('scales', 'scales')->middleware('permission:aul.grading_scales.read');
        Route::post('scales', 'createScale')->middleware('permission:aul.grading_scales.create');
        Route::put('scales/{id}', 'updateScale')->whereUuid('id')->middleware('permission:aul.grading_scales.update');
        Route::delete('scales/{id}', 'deleteScale')->whereUuid('id')->middleware('permission:aul.grading_scales.delete');
        Route::post('rules', 'createRule')->middleware('permission:aul.recommendation_rules.create');
        Route::put('rules/{id}', 'updateRule')->whereUuid('id')->middleware('permission:aul.recommendation_rules.update');
        Route::post('rules/{id}/run', 'runRule')->whereUuid('id')->middleware('permission:aul.recommendation_rules.generate');
    });
    // Conexión opcional con Moodle (SCR-AUL-19): configurar, probar, enlazar cursos, enviar matrículas y traer notas.
    Route::controller(MoodleController::class)->prefix('moodle')->group(function () {
        Route::get('/', 'show')->middleware('permission:aul.lms_connections.read');
        Route::put('/', 'save')->middleware('permission:aul.lms_connections.update');
        Route::post('test', 'test')->middleware(['permission:aul.lms_connections.verify', 'throttle:10,1']);
        Route::put('courses/{id}', 'link')->whereUuid('id')->middleware('permission:aul.lms_connections.update');
        Route::post('courses/{id}/push', 'push')->whereUuid('id')->middleware(['permission:aul.lms_connections.sync', 'throttle:10,1']);
        Route::post('courses/{id}/pull', 'pull')->whereUuid('id')->middleware(['permission:aul.lms_connections.sync', 'throttle:10,1']);
    });
    // M-AUL §11: avance y aprobados por área y cargo, y embudo de conversión de recomendaciones en Excel.
    Route::controller(AulReportsController::class)->prefix('reports')->group(function () {
        Route::get('progress', 'progress')->middleware('permission:aul.course_enrollments.read');
        Route::get('progress.xlsx', 'progressXlsx')->middleware('permission:aul.course_enrollments.read');
        Route::get('conversion.xlsx', 'conversionXlsx')->middleware('permission:aul.course_recommendations.read');
    });
    Route::get('banks/{id}/import/template', [QuestionImport::class, 'template'])->whereUuid('id')->middleware('permission:aul.questions.import');
    Route::post('banks/{id}/import/preview', [QuestionImport::class, 'preview'])->whereUuid('id')->middleware(['permission:aul.questions.import', 'throttle:30,1']);
    Route::post('banks/{id}/import', [QuestionImport::class, 'import'])->whereUuid('id')->middleware(['permission:aul.questions.import', 'throttle:10,1']);
});

// Trabajo diario del aula: libro de notas en Excel (SCR-AUL-06), matrícula por Excel (SCR-AUL-05), «Mi disponibilidad» (SCR-AUL-12),
// «Mis cursos» del capacitador con rezagados y mensajes (SCR-AUL-13), recomendar oferta o a empresa compradora con avisos
// (SCR-AUL-16), editar y aprobar en lote (SCR-AUL-17) e historial de Moodle (SCR-AUL-19).
Route::middleware(['auth:sanctum', 'company', 'module:AUL'])->prefix('aul/admin')->group(function () {
    Route::controller(AulWorkController::class)->group(function () {
        Route::get('courses/{id}/grades.xlsx', 'gradesXlsx')->whereUuid('id')->middleware('permission:aul.quiz_attempts.read');
        Route::get('my/availability', 'myAvailability')->middleware('permission:aul.trainer_availability.read');
        Route::delete('my/availability/{id}', 'deleteMyAvailability')->whereUuid('id')->middleware('permission:aul.trainer_availability.delete');
        Route::get('my/courses', 'myCourses')->middleware('permission:aul.courses.read');
        Route::get('my/courses.xlsx', 'myCoursesXlsx')->middleware(['permission:aul.quiz_attempts.read', 'throttle:30,1']);
        Route::get('courses/{id}/messages', 'messages')->whereUuid('id')->middleware('permission:aul.course_enrollments.read');
        Route::post('courses/{id}/messages', 'sendMessage')->whereUuid('id')->middleware(['permission:aul.course_enrollments.read', 'throttle:20,1']);
        Route::get('recommendations/targets', 'targets')->middleware('permission:aul.course_recommendations.create');
        Route::post('recommendations/preview', 'preview')->middleware('permission:aul.course_recommendations.create');
        Route::post('recommendations/external', 'recommendExternal')->middleware('permission:aul.course_recommendations.create');
        Route::post('recommendations/approve', 'approveBatch')->middleware('permission:aul.course_recommendations.update');
        Route::put('recommendations/{id}/message', 'editMessage')->whereUuid('id')->middleware('permission:aul.course_recommendations.update');
    });
    Route::controller(ParticipantImport::class)->prefix('courses/{id}/participants/import')->group(function () {
        Route::get('template', 'template')->whereUuid('id')->middleware('permission:aul.course_enrollments.create');
        Route::post('preview', 'preview')->whereUuid('id')->middleware(['permission:aul.course_enrollments.create', 'throttle:30,1']);
        Route::post('/', 'import')->whereUuid('id')->middleware(['permission:aul.course_enrollments.create', 'throttle:10,1']);
    });
    Route::get('moodle/history', [MoodleController::class, 'history'])->middleware('permission:aul.lms_connections.read');
});

// Activación por empresa del aula y de la venta de cursos (M-AUL RN-AUL-20/21). Sin el módulo activo también se consulta.
Route::middleware(['auth:sanctum', 'company'])->prefix('aul/settings')->group(function () {
    Route::get('/', [ModuleSettingsController::class, 'show']);
    Route::put('/', [ModuleSettingsController::class, 'update']);
});
