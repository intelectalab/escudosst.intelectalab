<?php

use App\Core\Http\Middleware\FlushChatbotIndex;
use App\Modules\WEB\Http\Controllers\AnalyticsController;
use App\Modules\WEB\Http\Controllers\BlogPostsController;
use App\Modules\WEB\Http\Controllers\CampaignsController;
use App\Modules\WEB\Http\Controllers\ChatbotController;
use App\Modules\WEB\Http\Controllers\ComplaintsController;
use App\Modules\WEB\Http\Controllers\ContentGuidelinesController;
use App\Modules\WEB\Http\Controllers\CookieConsentController;
use App\Modules\WEB\Http\Controllers\CrmController;
use App\Modules\WEB\Http\Controllers\DemoBookingController;
use App\Modules\WEB\Http\Controllers\DemoRequestsController;
use App\Modules\WEB\Http\Controllers\FineCalculatorController;
use App\Modules\WEB\Http\Controllers\HelpCenterController;
use App\Modules\WEB\Http\Controllers\HomeEditorController;
use App\Modules\WEB\Http\Controllers\IntegrationsController;
use App\Modules\WEB\Http\Controllers\LeadsController;
use App\Modules\WEB\Http\Controllers\LegalAcceptanceController;
use App\Modules\WEB\Http\Controllers\LegalDocumentsController;
use App\Modules\WEB\Http\Controllers\MediaController;
use App\Modules\WEB\Http\Controllers\MyTestimonialController;
use App\Modules\WEB\Http\Controllers\NewsletterController;
use App\Modules\WEB\Http\Controllers\PartnersController;
use App\Modules\WEB\Http\Controllers\PopupsController;
use App\Modules\WEB\Http\Controllers\ProductUpdatesController;
use App\Modules\WEB\Http\Controllers\PublicFormsController;
use App\Modules\WEB\Http\Controllers\PublicSiteController;
use App\Modules\WEB\Http\Controllers\ResourcesController;
use App\Modules\WEB\Http\Controllers\ReviewsController;
use App\Modules\WEB\Http\Controllers\SalesQuotesController;
use App\Modules\WEB\Http\Controllers\SavingsCalculatorController;
use App\Modules\WEB\Http\Controllers\SelfAssessmentController;
use App\Modules\WEB\Http\Controllers\SeoController;
use App\Modules\WEB\Http\Controllers\SiteAssetsController;
use App\Modules\WEB\Http\Controllers\SiteContentController;
use App\Modules\WEB\Http\Controllers\SiteMenuController;
use App\Modules\WEB\Http\Controllers\SitePagesController;
use App\Modules\WEB\Http\Controllers\SiteReportsController;
use App\Modules\WEB\Http\Controllers\SiteSettingsController;
use App\Modules\WEB\Http\Controllers\SuccessStoriesController;
use App\Modules\WEB\Http\Controllers\SuccessStoryInvitesController;
use App\Modules\WEB\Http\Controllers\TrustStatusController;
use App\Modules\WEB\Http\Controllers\WebinarsController;
use Illuminate\Support\Facades\Route;

// Métricas propias: solo llegan si el visitante aceptó cookies analíticas (lo controla el sitio).
Route::middleware('throttle:web-events')->post('public/events', [AnalyticsController::class, 'store']);
// M-WEB §11 y RN-WEB-10: 404 del sitio (agregado por ruta) y Core Web Vitals (solo con consentimiento analítico).
Route::middleware('throttle:web-events')->post('public/not-found', [SiteReportsController::class, 'notFound']);
Route::middleware('throttle:web-events')->post('public/web-vitals', [SiteReportsController::class, 'webVitals']);

// Chatbot: conversación con límite propio (cada mensaje es una llamada).
Route::middleware('throttle:web-chat')->prefix('public/chatbot')->group(function () {
    Route::get('/', [ChatbotController::class, 'config']);
    Route::post('start', [ChatbotController::class, 'start'])->middleware('throttle:web-chat-start');
    Route::post('message', [ChatbotController::class, 'message']);
    Route::post('lead', [ChatbotController::class, 'lead'])->middleware(['throttle:web-chat-lead', 'form.shield']);
    Route::post('rate', [ChatbotController::class, 'rate']);
    Route::post('handoff', [ChatbotController::class, 'handoff']);
    Route::post('learn', [ChatbotController::class, 'learn']);
});

// Sitio web público (sin sesión). Límite de uso por IP.
Route::middleware('throttle:web-read')->prefix('public')->group(function () {
    Route::get('site', [PublicSiteController::class, 'site']);
    Route::get('home', [HomeEditorController::class, 'publicShow']);
    Route::get('blog-posts', [BlogPostsController::class, 'index']);
    Route::get('pricing', [PublicSiteController::class, 'pricing']);
    Route::get('modules', [PublicSiteController::class, 'modules']);
    Route::get('legal/{slug}', [LegalDocumentsController::class, 'publicPage'])->where('slug', '[a-z0-9-]+');
    Route::get('complaints/info', [ComplaintsController::class, 'info']);
    Route::get('site/assets/{id}', [SiteAssetsController::class, 'show'])->whereUuid('id');
    Route::get('resources', [ResourcesController::class, 'publicIndex']);
    // v1.5-b: campañas, ventanas, integraciones, novedades, webinars, reseñas y calculadora de ahorro.
    Route::get('campaigns/{slug}', [CampaignsController::class, 'publicShow'])->where('slug', '[a-z0-9-]+');
    Route::get('popups', [PopupsController::class, 'publicIndex']);
    Route::get('integrations', [IntegrationsController::class, 'publicIndex']);
    Route::get('product-updates', [ProductUpdatesController::class, 'publicIndex']);
    Route::get('product-updates/{slug}', [ProductUpdatesController::class, 'publicShow'])->where('slug', '[a-z0-9-]+');
    Route::get('webinars', [WebinarsController::class, 'publicIndex']);
    Route::get('webinars/{slug}', [WebinarsController::class, 'publicShow'])->where('slug', '[a-z0-9-]+');
    Route::get('reviews', [ReviewsController::class, 'publicIndex']);
    Route::get('tools/savings-calculator', [SavingsCalculatorController::class, 'publicShow']);
    Route::get('tools/fine-calculator', [FineCalculatorController::class, 'parameters']);
    Route::get('tools/self-assessment', [SelfAssessmentController::class, 'show']);
    Route::get('tools/self-assessment/report/{id}', [SelfAssessmentController::class, 'report'])->whereUuid('id')->middleware('signed')->name('public.self-assessment.report');
    Route::get('resources/file/{slug}', [ResourcesController::class, 'file'])->where('slug', '[a-z0-9-]+')->middleware('signed')->name('public.resources.file');
    Route::get('site/sitemap', [SeoController::class, 'sitemap']);
    Route::get('site/redirects', [SeoController::class, 'activeRedirects']);
    Route::get('site/redirects/resolve', [SeoController::class, 'resolve']);
    Route::get('partners/ref/{code}', [PartnersController::class, 'checkCode'])->where('code', '[A-Za-z0-9-]{4,32}');
    Route::get('demo/slots', [DemoBookingController::class, 'slots']);
    Route::get('trust', [TrustStatusController::class, 'trust']);
    Route::get('status', [TrustStatusController::class, 'status']);
    Route::get('newsletter/issues', [NewsletterController::class, 'issues']);
    Route::get('newsletter/issues/{slug}', [NewsletterController::class, 'issue'])->where('slug', '[a-z0-9-]+');
    // SCR-WEB-47: apertura (imagen de 1 píxel) y clic (redirección firmada) de una entrega del boletín.
    Route::get('newsletter/o/{delivery}/{sig}', [NewsletterController::class, 'trackOpen'])->whereUuid('delivery')->where('sig', '[a-f0-9]{24}')->middleware('throttle:240,1');
    Route::get('newsletter/c/{delivery}/{sig}', [NewsletterController::class, 'trackClick'])->whereUuid('delivery')->where('sig', '[a-f0-9]{24}')->middleware('throttle:240,1');
    Route::get('help/popular', [HelpCenterController::class, 'popular']);
    Route::get('help/categories', [HelpCenterController::class, 'categories']);
    Route::get('help/articles', [HelpCenterController::class, 'articles']);
    Route::get('help/articles/{slug}', [HelpCenterController::class, 'article'])->where('slug', '[a-z0-9-]+');
    Route::get('faqs', [SiteContentController::class, 'publicFaqs']);
    Route::get('pages', [SitePagesController::class, 'publicIndex']);
    Route::get('pages/{slug}', [SitePagesController::class, 'publicShow'])->where('slug', '[a-z0-9/-]+');
    Route::get('testimonials', [SiteContentController::class, 'publicTestimonials']);
    Route::get('success-stories', [SuccessStoriesController::class, 'publicIndex']);
    Route::get('success-stories/{slug}', [SuccessStoriesController::class, 'publicShow'])->where('slug', '[a-z0-9-]+');
    Route::get('cookie-consent/policy', [CookieConsentController::class, 'policy']);
    Route::post('cookie-consent', [CookieConsentController::class, 'store']);
    // Clave pública del captcha (vacía si no se configuró): el sitio la usa para mostrarlo.
    Route::get('form-shield', [PublicFormsController::class, 'shieldConfig']);
});

// Formularios públicos: límite más estricto por IP, tiempo mínimo de llenado y captcha opcional (FormShield, DA-13).
Route::middleware(['throttle:web-forms', 'form.shield'])->prefix('public')->group(function () {
    Route::post('resources/{slug}/download', [ResourcesController::class, 'download'])->where('slug', '[a-z0-9-]+');
    Route::post('tools/fine-calculator', [FineCalculatorController::class, 'calculate']);
    Route::post('tools/self-assessment', [SelfAssessmentController::class, 'submit']);
    Route::post('tools/savings-calculator', [SavingsCalculatorController::class, 'calculate']);
    Route::post('webinars/{slug}/register', [WebinarsController::class, 'register'])->where('slug', '[a-z0-9-]+');
    Route::post('trial', [PublicFormsController::class, 'trial']);
    Route::post('partners', [PartnersController::class, 'apply']);
    Route::post('demo/book', [DemoBookingController::class, 'book']);
    Route::post('newsletter', [NewsletterController::class, 'subscribe']);
    Route::post('status/subscribe', [TrustStatusController::class, 'subscribe']);
    Route::post('demo-requests', [PublicFormsController::class, 'demoRequest']);
    Route::post('complaints', [ComplaintsController::class, 'store']);
});

// Seguimiento de una hoja: límite propio para que no se puedan probar claves al azar.
Route::middleware('throttle:web-sensitive')->prefix('public')->group(function () {
    Route::post('demo/manage/{token}/cancel', [DemoBookingController::class, 'cancel'])->where('token', '[A-Za-z0-9]{48}');
    Route::post('demo/manage/{token}/reschedule', [DemoBookingController::class, 'reschedule'])->where('token', '[A-Za-z0-9]{48}');
    Route::post('newsletter/confirm', [NewsletterController::class, 'confirm']);
    Route::post('webinars/cancel/{token}', [WebinarsController::class, 'cancelRegistration'])->where('token', '[A-Za-z0-9]{48}');
    Route::post('newsletter/unsubscribe/{token}', [NewsletterController::class, 'unsubscribe'])->where('token', '[a-f0-9]{64}');
    Route::post('help/articles/{slug}/feedback', [HelpCenterController::class, 'feedback'])->where('slug', '[a-z0-9-]+');
    Route::post('complaints/status', [ComplaintsController::class, 'status']);
});

// Casos de éxito por invitación: el cliente abre su enlace personal (token), cuenta su historia y firma;
// y puede retirar su autorización con el enlace de su correo.
Route::middleware('throttle:web-google-callback')->get('public/demo/google/callback', [DemoBookingController::class, 'googleCallback']);
Route::middleware('throttle:web-google-callback')->get('public/demo/microsoft/callback', [DemoBookingController::class, 'microsoftCallback']);
Route::middleware('throttle:web-demo-manage')->prefix('public/demo/manage')->group(function () {
    Route::get('{token}', [DemoBookingController::class, 'manage'])->where('token', '[A-Za-z0-9]{48}');
    Route::get('{token}/ics', [DemoBookingController::class, 'ics'])->where('token', '[A-Za-z0-9]{48}');
});
Route::middleware('throttle:web-story-read')->prefix('public/success-stories')->group(function () {
    Route::get('share/{token}', [SuccessStoryInvitesController::class, 'showShare'])->where('token', '[A-Za-z0-9]{48}');
    Route::get('withdraw/{token}', [SuccessStoryInvitesController::class, 'showWithdraw'])->where('token', '[A-Za-z0-9]{48}');
});
Route::middleware('throttle:web-story-write')->prefix('public/success-stories')->group(function () {
    Route::post('share/{token}', [SuccessStoryInvitesController::class, 'submitShare'])->where('token', '[A-Za-z0-9]{48}');
    Route::post('withdraw/{token}', [SuccessStoryInvitesController::class, 'withdraw'])->where('token', '[A-Za-z0-9]{48}');
});

// Cotización: enlace personal del cliente (aceptar o no, y enviar la constancia de pago).
Route::middleware('throttle:web-quote-read')->prefix('public/quotes')->group(function () {
    Route::get('{token}', [SalesQuotesController::class, 'publicShow'])->where('token', '[A-Za-z0-9]{48}');
    Route::get('{token}/pdf', [SalesQuotesController::class, 'publicPdf'])->where('token', '[A-Za-z0-9]{48}');
});
Route::middleware('throttle:web-quote-write')->prefix('public/quotes')->group(function () {
    Route::post('{token}/accept', [SalesQuotesController::class, 'accept'])->where('token', '[A-Za-z0-9]{48}');
    Route::post('{token}/reject', [SalesQuotesController::class, 'reject'])->where('token', '[A-Za-z0-9]{48}');
    Route::post('{token}/payment', [SalesQuotesController::class, 'payment'])->where('token', '[A-Za-z0-9]{48}');
});

// Panel del dueño · Sitio web (SCR-WEB-21 y SCR-WEB-24)
Route::middleware(['auth:sanctum', 'platform', FlushChatbotIndex::class])->prefix('internal/site')->group(function () {
    Route::get('settings', [SiteSettingsController::class, 'show']);
    Route::get('quotes', [SalesQuotesController::class, 'index']);
    // Campañas, ventanas, integraciones, novedades, webinars, reseñas, calculadora de ahorro y lineamientos.
    Route::get('campaigns', [CampaignsController::class, 'index']);
    Route::post('campaigns', [CampaignsController::class, 'store']);
    Route::put('campaigns/{id}', [CampaignsController::class, 'update'])->whereUuid('id');
    Route::post('campaigns/{id}/{action}', [CampaignsController::class, 'act'])->whereUuid('id')->whereIn('action', ['activate', 'pause', 'finish']);
    Route::get('popups', [PopupsController::class, 'index']);
    Route::post('popups', [PopupsController::class, 'store']);
    Route::put('popups/{id}', [PopupsController::class, 'update'])->whereUuid('id');
    Route::post('popups/{id}/{action}', [PopupsController::class, 'act'])->whereUuid('id')->whereIn('action', ['activate', 'pause']);
    Route::delete('popups/{id}', [PopupsController::class, 'destroy'])->whereUuid('id');
    Route::get('integrations', [IntegrationsController::class, 'index']);
    Route::post('integrations', [IntegrationsController::class, 'store']);
    Route::put('integrations/{id}', [IntegrationsController::class, 'update'])->whereUuid('id');
    Route::post('integrations/{id}/{action}', [IntegrationsController::class, 'act'])->whereUuid('id')->whereIn('action', ['publish', 'hide']);
    Route::delete('integrations/{id}', [IntegrationsController::class, 'destroy'])->whereUuid('id');
    Route::get('product-updates', [ProductUpdatesController::class, 'index']);
    Route::post('product-updates', [ProductUpdatesController::class, 'store']);
    Route::put('product-updates/{id}', [ProductUpdatesController::class, 'update'])->whereUuid('id');
    Route::post('product-updates/{id}/{action}', [ProductUpdatesController::class, 'act'])->whereUuid('id')->whereIn('action', ['publish', 'archive']);
    Route::get('webinars', [WebinarsController::class, 'index']);
    Route::post('webinars', [WebinarsController::class, 'store']);
    Route::put('webinars/{id}', [WebinarsController::class, 'update'])->whereUuid('id');
    Route::post('webinars/{id}/{action}', [WebinarsController::class, 'act'])->whereUuid('id')->whereIn('action', ['publish', 'live', 'finish', 'cancel']);
    Route::get('webinars/{id}/registrations', [WebinarsController::class, 'registrations'])->whereUuid('id');
    Route::post('webinars/registrations/{rid}/{status}', [WebinarsController::class, 'mark'])->whereUuid('rid')->whereIn('status', ['attended', 'no_show', 'registered']);
    Route::get('reviews', [ReviewsController::class, 'show']);
    Route::put('reviews', [ReviewsController::class, 'save'])->middleware('platform.owner');
    Route::post('reviews/refresh', [ReviewsController::class, 'refresh'])->middleware('platform.owner');
    Route::get('savings-calculator', [SavingsCalculatorController::class, 'show']);
    Route::put('savings-calculator', [SavingsCalculatorController::class, 'save']);
    Route::post('savings-calculator/publish', [SavingsCalculatorController::class, 'publish'])->middleware('platform.owner');
    Route::get('guidelines', [ContentGuidelinesController::class, 'show']);
    Route::put('guidelines', [ContentGuidelinesController::class, 'save'])->middleware('platform.owner');
    Route::get('quotes/settings', [SalesQuotesController::class, 'settings']);
    Route::put('quotes/settings', [SalesQuotesController::class, 'saveSettings']);
    Route::get('quotes/new', [SalesQuotesController::class, 'prefill']);
    Route::post('quotes/preview', [SalesQuotesController::class, 'preview']);
    Route::post('quotes', [SalesQuotesController::class, 'store']);
    Route::get('quotes/{id}', [SalesQuotesController::class, 'show'])->whereUuid('id');
    Route::put('quotes/{id}', [SalesQuotesController::class, 'update'])->whereUuid('id');
    Route::post('quotes/{id}/{action}', [SalesQuotesController::class, 'act'])->whereUuid('id')->whereIn('action', ['send', 'cancel', 'reject-evidence', 'confirm-payment']);
    Route::get('quotes/{id}/file/{kind}', [SalesQuotesController::class, 'file'])->whereUuid('id')->whereIn('kind', ['pdf', 'evidence']);
    Route::patch('settings', [SiteSettingsController::class, 'update']);
    Route::put('settings/home-video', [SiteSettingsController::class, 'saveHomeVideo']);
    Route::get('home', [HomeEditorController::class, 'show']);
    Route::put('home', [HomeEditorController::class, 'update']);
    Route::delete('settings/home-video', [SiteSettingsController::class, 'removeHomeVideo']);
    Route::get('legal', [LegalDocumentsController::class, 'index']);
    Route::patch('legal/versions/{version}', [LegalDocumentsController::class, 'saveDraft'])->whereUuid('version');
    Route::post('legal/versions/{version}/publish', [LegalDocumentsController::class, 'publish'])->whereUuid('version')->middleware('platform.owner');
    Route::post('legal/{document}/versions', [LegalDocumentsController::class, 'newVersion'])->whereUuid('document');
    Route::get('requests', [DemoRequestsController::class, 'index']);
    Route::patch('requests/{id}', [DemoRequestsController::class, 'update'])->whereUuid('id');
    Route::post('requests/{id}/assign', [DemoRequestsController::class, 'assign'])->whereUuid('id')->middleware('platform.owner');
    Route::post('requests/{id}/convert', [DemoRequestsController::class, 'convert'])->whereUuid('id')->middleware(['platform.owner', 'throttle:20,1']);
    Route::post('assets/{kind}', [SiteAssetsController::class, 'store'])->whereIn('kind', ['logo', 'logo_dark', 'favicon']);
    Route::delete('assets/{kind}', [SiteAssetsController::class, 'destroy'])->whereIn('kind', ['logo', 'logo_dark', 'favicon']);
    Route::get('menu', [SiteMenuController::class, 'show']);
    Route::put('menu', [SiteMenuController::class, 'update']);
    Route::post('testimonials/{id}/{kind}', [SiteContentController::class, 'testimonialUpload'])->whereUuid('id')->whereIn('kind', ['consent', 'logo', 'company_consent']);
    Route::get('testimonials/{id}/{kind}', [SiteContentController::class, 'testimonialConsent'])->whereUuid('id')->whereIn('kind', ['consent', 'company_consent']);
    Route::delete('testimonials/{id}/logo', [SiteContentController::class, 'testimonialRemoveLogo'])->whereUuid('id');
    Route::get('{kind}', [SiteContentController::class, 'index'])->whereIn('kind', ['faqs', 'testimonials', 'products']);
    Route::post('{kind}', [SiteContentController::class, 'store'])->whereIn('kind', ['faqs', 'testimonials', 'products']);
    Route::patch('{kind}/{id}', [SiteContentController::class, 'update'])->whereIn('kind', ['faqs', 'testimonials', 'products'])->whereUuid('id');
    Route::delete('{kind}/{id}', [SiteContentController::class, 'destroy'])->whereIn('kind', ['faqs', 'testimonials', 'products'])->whereUuid('id');
    Route::get('self-assessment', [SelfAssessmentController::class, 'index']);
    Route::get('self-assessment/{id}', [SelfAssessmentController::class, 'showVersion'])->whereUuid('id');
    Route::post('self-assessment/{id}/copy', [SelfAssessmentController::class, 'copy'])->whereUuid('id');
    Route::patch('self-assessment/{id}', [SelfAssessmentController::class, 'update'])->whereUuid('id');
    Route::put('self-assessment/{id}/questions', [SelfAssessmentController::class, 'saveQuestions'])->whereUuid('id');
    Route::post('self-assessment/{id}/publish', [SelfAssessmentController::class, 'publish'])->whereUuid('id')->middleware('platform.owner');
    Route::get('fine-calculator', [FineCalculatorController::class, 'panel']);
    Route::post('fine-calculator/{k}', [FineCalculatorController::class, 'saveParameter'])->whereIn('k', ['uit', 'micro', 'small', 'non_mype', 'discount'])->middleware('platform.owner');
    Route::get('resources', [ResourcesController::class, 'index']);
    Route::post('resources', [ResourcesController::class, 'store']);
    Route::patch('resources/{id}', [ResourcesController::class, 'update'])->whereUuid('id');
    Route::post('resources/{id}/{action}', [ResourcesController::class, 'act'])->whereUuid('id')->whereIn('action', ['publish', 'archive'])->middleware('platform.owner');
    Route::delete('resources/{id}', [ResourcesController::class, 'destroy'])->whereUuid('id')->middleware('platform.owner');
    Route::get('media', [MediaController::class, 'index']);
    Route::post('media', [MediaController::class, 'store']);
    Route::patch('media/{id}', [MediaController::class, 'update'])->whereUuid('id');
    Route::post('media/{id}/replace', [MediaController::class, 'replace'])->whereUuid('id');
    Route::get('media/{id}/usages', [MediaController::class, 'usages'])->whereUuid('id');
    Route::delete('media/{id}', [MediaController::class, 'destroy'])->whereUuid('id')->middleware('platform.owner');
    Route::get('success-stories/{id}/gallery', [SuccessStoriesController::class, 'gallery'])->whereUuid('id');
    Route::put('success-stories/{id}/gallery', [SuccessStoriesController::class, 'saveGallery'])->whereUuid('id');
    Route::get('reports/links', [SiteReportsController::class, 'links']);
    Route::post('reports/links/{id}/resolve', [SiteReportsController::class, 'resolveLink'])->whereUuid('id')->middleware('platform.owner');
    Route::get('reports/cookie-consents', [SiteReportsController::class, 'cookieConsents']);
    Route::get('reports/media', [SiteReportsController::class, 'media']);
    Route::get('reports/web-vitals', [SiteReportsController::class, 'webVitalsReport']);
    Route::get('redirects', [SeoController::class, 'index']);
    Route::post('redirects', [SeoController::class, 'store'])->middleware('platform.owner');
    Route::patch('redirects/{id}', [SeoController::class, 'update'])->whereUuid('id')->middleware('platform.owner');
    Route::delete('redirects/{id}', [SeoController::class, 'destroy'])->whereUuid('id')->middleware('platform.owner');
    Route::middleware('platform.owner')->prefix('crm')->group(function () {   // Soporte no ve la conexión (RN-WEB-78)
        Route::get('/', [CrmController::class, 'index']);
        Route::patch('/', [CrmController::class, 'update']);
        Route::post('test', [CrmController::class, 'test'])->middleware('throttle:web-crm-test');
        Route::post('{action}', [CrmController::class, 'setStatus'])->whereIn('action', ['activate', 'pause']);
        Route::post('events/{action}', [CrmController::class, 'events'])->whereIn('action', ['retry', 'skip']);
    });
    Route::get('chatbot', [ChatbotController::class, 'index']);
    Route::get('chatbot/conversations/{id}', [ChatbotController::class, 'conversation'])->whereUuid('id');
    Route::patch('chatbot/settings', [ChatbotController::class, 'updateSettings'])->middleware('platform.owner');
    Route::post('chatbot/intents', [ChatbotController::class, 'saveIntent']);
    Route::post('chatbot/intents/test', [ChatbotController::class, 'test']);
    Route::get('chatbot/aliases', [ChatbotController::class, 'aliases']);
    Route::get('chatbot/targets', [ChatbotController::class, 'targets']);
    Route::post('chatbot/aliases', [ChatbotController::class, 'teach'])->middleware('platform.owner');
    Route::patch('chatbot/aliases/{id}', [ChatbotController::class, 'setAlias'])->whereUuid('id')->middleware('platform.owner');
    Route::patch('chatbot/intents/{id}', [ChatbotController::class, 'saveIntent'])->whereUuid('id');
    Route::post('chatbot/intents/{id}/{action}', [ChatbotController::class, 'actIntent'])->whereUuid('id')->whereIn('action', ['publish', 'archive', 'delete'])->middleware('platform.owner');
    Route::get('demos', [DemoBookingController::class, 'index']);
    Route::get('demos/free-slots', [DemoBookingController::class, 'freeSlots']);
    Route::patch('demos/settings', [DemoBookingController::class, 'updateSettings'])->middleware('platform.owner');
    Route::post('demos/hosts', [DemoBookingController::class, 'saveHost'])->middleware('platform.owner');
    Route::patch('demos/hosts/{id}', [DemoBookingController::class, 'saveHost'])->whereUuid('id')->middleware('platform.owner');
    Route::post('demos/blackouts', [DemoBookingController::class, 'addBlackout'])->middleware('platform.owner');
    Route::put('demos/my-availability', [DemoBookingController::class, 'myAvailability']);
    Route::post('demos/my-blackouts', [DemoBookingController::class, 'myBlackout']);
    Route::get('demos/hosts/{id}/google/connect', [DemoBookingController::class, 'googleConnect'])->whereUuid('id');
    Route::delete('demos/hosts/{id}/google', [DemoBookingController::class, 'googleDisconnect'])->whereUuid('id');
    Route::get('demos/hosts/{id}/microsoft/connect', [DemoBookingController::class, 'microsoftConnect'])->whereUuid('id');
    Route::delete('demos/hosts/{id}/microsoft', [DemoBookingController::class, 'microsoftDisconnect'])->whereUuid('id');
    Route::delete('demos/blackouts/{id}', [DemoBookingController::class, 'deleteBlackout'])->whereUuid('id')->middleware('platform.owner');
    Route::post('demos/meetings', [DemoBookingController::class, 'propose'])->middleware('platform.owner');
    Route::post('demos/meetings/{id}/{action}', [DemoBookingController::class, 'act'])->whereUuid('id')->whereIn('action', ['assign', 'confirm', 'move', 'cancel', 'complete']);
    Route::get('analytics', [AnalyticsController::class, 'summary']);
    Route::get('analytics/export', [AnalyticsController::class, 'export'])->middleware('platform.owner');
    Route::get('trust-status', [TrustStatusController::class, 'index']);
    Route::get('subprocessors/registry', [TrustStatusController::class, 'processingRegistry'])->middleware('platform.owner');
    Route::post('subprocessors', [TrustStatusController::class, 'saveSubprocessor'])->middleware('platform.owner');
    Route::patch('subprocessors/{id}', [TrustStatusController::class, 'saveSubprocessor'])->whereUuid('id')->middleware('platform.owner');
    Route::delete('subprocessors/{id}', [TrustStatusController::class, 'deleteSubprocessor'])->whereUuid('id')->middleware('platform.owner');
    Route::post('subprocessors/notify', [TrustStatusController::class, 'notifySubprocessors'])->middleware(['platform.owner', 'throttle:web-subprocessors-notify']);
    Route::patch('status-components/{id}', [TrustStatusController::class, 'updateComponent'])->whereUuid('id')->middleware('platform.owner');
    Route::post('status-incidents', [TrustStatusController::class, 'storeIncident']);
    Route::patch('status-incidents/{id}', [TrustStatusController::class, 'updateIncident'])->whereUuid('id');
    Route::delete('status-incidents/{id}', [TrustStatusController::class, 'deleteIncident'])->whereUuid('id');
    Route::post('status-incidents/{id}/publish', [TrustStatusController::class, 'publishIncident'])->whereUuid('id')->middleware('platform.owner');
    Route::post('status-incidents/{id}/updates', [TrustStatusController::class, 'addUpdate'])->whereUuid('id');
    Route::get('newsletter', [NewsletterController::class, 'index']);
    Route::post('newsletter/issues', [NewsletterController::class, 'store']);
    Route::patch('newsletter/issues/{id}', [NewsletterController::class, 'update'])->whereUuid('id');
    Route::delete('newsletter/issues/{id}', [NewsletterController::class, 'destroy'])->whereUuid('id');
    Route::post('newsletter/issues/{id}/test', [NewsletterController::class, 'test'])->whereUuid('id')->middleware('throttle:web-newsletter-test');
    Route::post('newsletter/issues/{id}/send', [NewsletterController::class, 'send'])->whereUuid('id')->middleware('platform.owner');
    Route::post('newsletter/issues/{id}/cancel', [NewsletterController::class, 'cancel'])->whereUuid('id')->middleware('platform.owner');
    Route::get('partners', [PartnersController::class, 'index']);
    Route::post('partners/{id}/review', [PartnersController::class, 'review'])->whereUuid('id')->middleware('platform.owner');
    Route::patch('partners/codes/{id}', [PartnersController::class, 'updateCode'])->whereUuid('id')->middleware('platform.owner');
    Route::patch('partners/referrals/{id}', [PartnersController::class, 'updateReferral'])->whereUuid('id')->middleware('platform.owner');
    Route::get('help', [HelpCenterController::class, 'index']);
    Route::post('help/categories', [HelpCenterController::class, 'storeCategory']);
    Route::post('help/search-misses/{id}/resolve', [HelpCenterController::class, 'resolveMiss'])->whereUuid('id');
    Route::patch('help/categories/{id}', [HelpCenterController::class, 'updateCategory'])->whereUuid('id');
    Route::delete('help/categories/{id}', [HelpCenterController::class, 'destroyCategory'])->whereUuid('id')->middleware('platform.owner');
    Route::post('help/articles', [HelpCenterController::class, 'storeArticle']);
    Route::patch('help/articles/{id}', [HelpCenterController::class, 'updateArticle'])->whereUuid('id');
    Route::get('help/articles/{id}/feedback', [HelpCenterController::class, 'articleFeedback'])->whereUuid('id');
    Route::post('help/articles/{id}/{action}', [HelpCenterController::class, 'actArticle'])->whereUuid('id')->whereIn('action', ['publish', 'archive'])->middleware('platform.owner');
    Route::delete('help/articles/{id}', [HelpCenterController::class, 'destroyArticle'])->whereUuid('id')->middleware('platform.owner');
    Route::get('seo', [SeoController::class, 'seo']);
    Route::get('seo/pages', [SeoController::class, 'pages']);
    Route::patch('seo', [SeoController::class, 'updateSeo'])->middleware('platform.owner');
    Route::get('success-stories/authorization-text', [SuccessStoryInvitesController::class, 'template']);
    Route::put('success-stories/authorization-text', [SuccessStoryInvitesController::class, 'saveTemplate'])->middleware('platform.owner');
    Route::get('success-stories/clients', [SuccessStoryInvitesController::class, 'clients']);
    Route::get('success-stories/invites', [SuccessStoryInvitesController::class, 'index']);
    Route::post('success-stories/invites', [SuccessStoryInvitesController::class, 'store']);
    Route::post('success-stories/invites/{id}/resend', [SuccessStoryInvitesController::class, 'resend'])->whereUuid('id');
    Route::delete('success-stories/invites/{id}', [SuccessStoryInvitesController::class, 'destroy'])->whereUuid('id');
    Route::get('success-stories/{id}/consents', [SuccessStoryInvitesController::class, 'consents'])->whereUuid('id');
    Route::get('success-stories/{id}/consents/{consentId}/file', [SuccessStoryInvitesController::class, 'consentFile'])->whereUuid('id')->whereUuid('consentId');
    Route::get('success-stories', [SuccessStoriesController::class, 'index']);
    Route::post('success-stories', [SuccessStoriesController::class, 'store']);
    Route::get('success-stories/{id}', [SuccessStoriesController::class, 'show'])->whereUuid('id');
    Route::patch('success-stories/{id}', [SuccessStoriesController::class, 'update'])->whereUuid('id');
    Route::delete('success-stories/{id}', [SuccessStoriesController::class, 'destroy'])->whereUuid('id');
    Route::post('success-stories/{id}/actions', [SuccessStoriesController::class, 'act'])->whereUuid('id')->middleware('platform.owner');
    Route::post('success-stories/{id}/{kind}', [SuccessStoriesController::class, 'upload'])->whereUuid('id')->whereIn('kind', ['logo', 'consent']);
    Route::delete('success-stories/{id}/logo', [SuccessStoriesController::class, 'removeLogo'])->whereUuid('id');
    Route::get('success-stories/{id}/consent', [SuccessStoriesController::class, 'consent'])->whereUuid('id');
    Route::get('pages', [SitePagesController::class, 'index']);
    Route::post('pages', [SitePagesController::class, 'store']);
    Route::get('pages/{id}', [SitePagesController::class, 'show'])->whereUuid('id');
    Route::patch('pages/{id}', [SitePagesController::class, 'update'])->whereUuid('id');
    Route::post('pages/{id}/publish', [SitePagesController::class, 'publish'])->whereUuid('id')->middleware('platform.owner');
    Route::post('pages/{id}/archive', [SitePagesController::class, 'archive'])->whereUuid('id')->middleware('platform.owner');
    Route::post('pages/{id}/review', [SitePagesController::class, 'review'])->whereUuid('id');
    Route::post('pages/{id}/schedule', [SitePagesController::class, 'schedule'])->whereUuid('id')->middleware('platform.owner');
    Route::post('pages/{id}/unschedule', [SitePagesController::class, 'unschedule'])->whereUuid('id')->middleware('platform.owner');
    Route::get('pages/{id}/versions', [SitePagesController::class, 'versions'])->whereUuid('id');
    Route::post('pages/{id}/versions/{number}/restore', [SitePagesController::class, 'restore'])->whereUuid('id')->whereNumber('number');
    Route::get('leads', [LeadsController::class, 'index']);
    Route::get('leads/export', [LeadsController::class, 'export'])->middleware('platform.owner');
    Route::post('leads/assign', [LeadsController::class, 'assign'])->middleware('platform.owner');
    Route::get('leads/{id}', [LeadsController::class, 'show'])->whereUuid('id');
    Route::patch('leads/{id}', [LeadsController::class, 'update'])->whereUuid('id');
    Route::post('leads/{id}/anonymize', [LeadsController::class, 'anonymize'])->whereUuid('id')->middleware('platform.owner');
    Route::get('complaints', [ComplaintsController::class, 'index']);
    Route::get('complaints/export', [ComplaintsController::class, 'export'])->middleware('platform.owner');
    Route::get('complaints/{id}', [ComplaintsController::class, 'show'])->whereUuid('id');
    Route::get('complaints/{id}/answer-file', [ComplaintsController::class, 'answerFile'])->whereUuid('id');
    Route::delete('complaints/{id}', [ComplaintsController::class, 'destroy'])->whereUuid('id');
    Route::delete('complaints/{id}/events/{eventId}', [ComplaintsController::class, 'destroy'])->whereUuid('id')->whereUuid('eventId');
    Route::post('complaints/{id}/actions', [ComplaintsController::class, 'act'])->whereUuid('id');
});

// Re-aceptación de políticas: el usuario de la sesión (sin empresa activa).
Route::middleware('auth:sanctum')->group(function () {
    Route::get('me/legal-pending', [LegalAcceptanceController::class, 'pending']);
    Route::get('me/help', [HelpCenterController::class, 'contextual'])->middleware('throttle:web-help');
    Route::get('me/product-updates', [ProductUpdatesController::class, 'inApp'])->middleware('throttle:web-help');
    Route::post('me/legal-accept', [LegalAcceptanceController::class, 'accept']);
});
// WEB-14: historial de aceptaciones (las propias y, para el administrador de cuenta, las de su cuenta).
Route::middleware(['auth:sanctum', 'company'])->get('me/legal-acceptances', [LegalAcceptanceController::class, 'history']);
// M-WEB §4: el administrador de cuenta envía un testimonio de su empresa con consentimiento (queda pendiente del Dueño).
Route::middleware(['auth:sanctum', 'company'])->group(function () {
    Route::get('me/testimonials', [MyTestimonialController::class, 'index']);
    Route::post('me/testimonials', [MyTestimonialController::class, 'store'])->middleware('throttle:10,1');
});
