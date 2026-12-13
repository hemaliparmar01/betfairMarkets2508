<?php

use App\Http\Controllers\Users\AmericanFootball\AmericanFootballController;
use App\Http\Controllers\Users\AuthController;
use App\Http\Controllers\Users\Baseball\BaseballController;
use App\Http\Controllers\Users\Basketball\BasketballController;
use App\Http\Controllers\Users\BetfairChartController;
use App\Http\Controllers\Users\BroadcastAuthBatchController;
use App\Http\Controllers\Users\ContactController;
use App\Http\Controllers\Users\Cricket\CricketController;
use App\Http\Controllers\Users\FavoriteController;
use App\Http\Controllers\Users\FeatureRequestController;
use App\Http\Controllers\Users\Football\FootballController;
use App\Http\Controllers\Users\Football\OddsMonitorController;
use App\Http\Controllers\Users\Greyhounds\GreyhoundsController;
use App\Http\Controllers\Users\HorseRacing\HorseRacingController;
use App\Http\Controllers\Users\IceHockey\IceHockeyController;
use App\Http\Controllers\Users\MarketActivityQuoteController;
use App\Http\Controllers\Users\MarketVectorsGuideController;
use App\Http\Controllers\Users\MatchScenarioController;
use App\Http\Controllers\Users\MatchVolumeController;
use App\Http\Controllers\Users\NotificationController;
use App\Http\Controllers\Users\SessionStatusController;
use App\Http\Controllers\Users\StaticPageController;
use App\Http\Controllers\Users\SubscriptionController;
use App\Http\Controllers\Users\SubscriptionPaymentController;
use App\Http\Controllers\Users\Tennis\TennisController;
use App\Http\Middleware\Admin\AuthMiddleware;
use App\Http\Middleware\EnsureFixtureAccess;
use App\Http\Middleware\ProtectPublicForm;
use App\Services\CustomerAuthService;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\Rule;
use Illuminate\View\Middleware\ShareErrorsFromSession;

Route::post('locale', function (Request $request): RedirectResponse {
    $data = $request->validate(['locale' => ['required', 'string', Rule::in(array_keys(config('app.supported_locales')))]]);
    $request->session()->put('locale', $data['locale']);
    app()->setLocale($data['locale']);
    $returnTo = $request->input('return_to', '/');
    if (! is_string($returnTo) || ! str_starts_with($returnTo, '/') || str_starts_with($returnTo, '//') || str_contains($returnTo, '\\') || preg_match('/[\x00-\x1F\x7F]/', $returnTo)) {
        $returnTo = '/';
    }

    return redirect($returnTo);
})->name('locale.update');

Route::get('popup', function () {
    return view('popup');
});

Route::post('auth/infobip/delivery/{messageId}', [AuthController::class, 'smsDelivery'])
    ->whereUuid('messageId')->middleware('signed:relative')->name('customers.sms.delivery')
    ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, CustomerAuthService::class, PreventRequestForgery::class]);

Route::middleware('guest:customers')->group(function () {
    Route::get('login', [AuthController::class, 'login'])->name('login');
    Route::post('login/mobile/send-code', [AuthController::class, 'sendLoginCode'])->middleware(['throttle:account-messages', ProtectPublicForm::class.':login_otp'])->name('login.mobile.send-code');
    Route::get('login/mobile/verification', [AuthController::class, 'loginCode'])->name('login.mobile.verification');
    Route::post('login/mobile/verify-code', [AuthController::class, 'verifyLoginCode'])->middleware('throttle:10,1')->name('login.mobile.verify-code');
    Route::post('login/mobile/resend-code', [AuthController::class, 'resendLoginCode'])->middleware(['throttle:account-messages', ProtectPublicForm::class.':resend'])->name('login.mobile.resend-code');
    Route::get('forgot-password', [AuthController::class, 'forgotPassword'])->name('customers.password.request');
    Route::post('forgot-password', [AuthController::class, 'sendPasswordReset'])->middleware(['throttle:account-messages', ProtectPublicForm::class.':password_reset'])->name('customers.password.email');
    Route::get('reset-password/{token}', [AuthController::class, 'resetPassword'])->name('customers.password.reset');
    Route::post('reset-password', [AuthController::class, 'updatePassword'])->middleware('throttle:10,1')->name('customers.password.update');
    Route::get('register', [AuthController::class, 'register'])->name('register');
    Route::get('verify-email', [AuthController::class, 'verification'])->name('customers.verification');
    Route::post('verify-email', [AuthController::class, 'verifyEmail'])->middleware('throttle:20,10')->name('customers.verification.verify');
    Route::post('verify-email/resend', [AuthController::class, 'resendVerification'])->middleware(['throttle:account-messages', ProtectPublicForm::class.':resend'])->name('customers.verification.resend');
    Route::post('login', [AuthController::class, 'authenticate'])->middleware(['throttle:account-access', ProtectPublicForm::class.':login'])->name('login.store');
    Route::post('register', [AuthController::class, 'store'])->middleware(['throttle:registration-forms', ProtectPublicForm::class.':register'])->name('register.store');
    Route::post('login/logout-previous-sessions', [AuthController::class, 'confirmLogin'])->middleware('throttle:account-access')->name('login.sessions.confirm');
    // Route::post('login', [AuthController::class, 'authenticate'])->middleware('throttle:30,1')->name('login.store');
    // Route::post('register', [AuthController::class, 'store'])->middleware('throttle:5,60')->name('register.store');
    // Route::post('login/logout-previous-sessions', [AuthController::class, 'confirmLogin'])->middleware('throttle:10,1')->name('login.sessions.confirm');
    Route::post('login/cancel', [AuthController::class, 'cancelLogin'])->name('login.sessions.cancel');
});
Route::get('auth/session-status', SessionStatusController::class)->middleware('auth:customers')->name('customers.session-status');
Route::post('logout', [AuthController::class, 'logout'])->middleware('auth:customers')->name('logout');
Route::post('broadcasting/auth/batch', BroadcastAuthBatchController::class)
    ->middleware(['auth:customers', 'throttle:120,1'])->name('broadcasting.auth.batch');
Route::get('my-profile', [AuthController::class, 'profile'])->middleware('auth:customers')->name('customers.profile');
Route::put('my-profile', [AuthController::class, 'updateProfile'])->middleware('auth:customers')->name('customers.profile.update');
Route::get('my-profile/avatar', [AuthController::class, 'avatar'])->middleware('auth:customers')->name('customers.avatar');

Route::get('/', [StaticPageController::class, 'home'])->name('home');
Route::get('/en/market-scenarios', [MatchScenarioController::class, 'index'])->defaults('locale', 'en')->middleware(EnsureFixtureAccess::class)->name('scenarios.en');
Route::get('/market-scenarios', [MatchScenarioController::class, 'index'])->defaults('locale', 'ka')->middleware(EnsureFixtureAccess::class)->name('scenarios.ka');
Route::get('/en/volume-rating', [MatchVolumeController::class, 'index'])->defaults('locale', 'en')->middleware(EnsureFixtureAccess::class)->name('volume-rating.en');
Route::get('/volume-rating', [MatchVolumeController::class, 'index'])->defaults('locale', 'ka')->middleware(EnsureFixtureAccess::class)->name('volume-rating.ka');
Route::get('/volume-rating/data', [MatchVolumeController::class, 'snapshot'])->middleware(EnsureFixtureAccess::class)->name('volume-rating.data');
Route::get('football', [FootballController::class, 'football'])->name('football.home')->middleware(EnsureFixtureAccess::class);
Route::get('market-activity/quote', MarketActivityQuoteController::class)->middleware('auth:customers')->name('market-activity.quote');
Route::post('favorites/toggle', [FavoriteController::class, 'toggle'])->middleware('auth:customers')->name('favorites.toggle');
Route::prefix('football')->name('football.')->group(function () {
    Route::get('/matches/{matchId}/predictions', [FootballController::class, 'predictions'])->whereNumber('matchId')->name('matches.predictions');
    Route::get('/matches/{matchId}', [FootballController::class, 'matchDetail'])->name('matches.show');
    Route::get('/matches/{matchId}/statistics', [FootballController::class, 'statistics'])->whereNumber('matchId')->name('matches.statistics');
    Route::get('/market-activity', [FootballController::class, 'marketActivity'])->name('market-activity');
    Route::get('/pinnacle-odds', [FootballController::class, 'marketActivity'])->name('pinnacle-odds');
    Route::get('/betfair-odds', [OddsMonitorController::class, 'index'])->middleware(EnsureFixtureAccess::class)->name('betfair-odds');
    Route::get('/betfair-odds/data', [OddsMonitorController::class, 'snapshot'])->middleware(EnsureFixtureAccess::class)->name('betfair-odds.data');
    Route::post('filter-football', [FootballController::class, 'filterFootball'])->name('filter-football')->middleware(EnsureFixtureAccess::class);
    Route::post('websocket-football', [FootballController::class, 'websocketFootball'])->middleware(EnsureFixtureAccess::class);
});

Route::prefix('cricket')->name('cricket.')->group(function () {
    Route::get('/', [CricketController::class, 'cricket'])->name('home')->middleware(EnsureFixtureAccess::class);
    Route::get('matches/{matchId}', [CricketController::class, 'matchDetail'])->name('matches.show');
    Route::get('market-activity', [CricketController::class, 'marketActivity'])->name('market-activity');
    Route::post('filter-cricket', [CricketController::class, 'filterCricket'])->name('filter-cricket')->middleware(EnsureFixtureAccess::class);
    Route::post('websocket-cricket', [CricketController::class, 'websocketCricket'])->name('websocket-cricket')->middleware(EnsureFixtureAccess::class);
});

Route::prefix('icehockey')->name('icehockey.')->group(function () {
    Route::get('/', [IceHockeyController::class, 'icehockey'])->name('home')->middleware(EnsureFixtureAccess::class);
    Route::get('matches/{matchId}', [IceHockeyController::class, 'matchDetail'])->name('matches.show');
    Route::get('market-activity', [IceHockeyController::class, 'marketActivity'])->name('market-activity');
    Route::post('filter-icehockey', [IceHockeyController::class, 'filterIceHockey'])->name('filter-icehockey')->middleware(EnsureFixtureAccess::class);
    Route::post('websocket-icehockey', [IceHockeyController::class, 'websocketIceHockey'])->name('websocket-icehockey')->middleware(EnsureFixtureAccess::class);
});

Route::prefix('americanfootball')->name('americanfootball.')->group(function () {
    Route::get('/', [AmericanFootballController::class, 'americanfootball'])->name('home')->middleware(EnsureFixtureAccess::class);
    Route::get('matches/{matchId}', [AmericanFootballController::class, 'matchDetail'])->name('matches.show');
    Route::get('market-activity', [AmericanFootballController::class, 'marketActivity'])->name('market-activity');
    Route::post('filter-americanfootball', [AmericanFootballController::class, 'filterAmericanFootball'])->name('filter-americanfootball')->middleware(EnsureFixtureAccess::class);
    Route::post('websocket-americanfootball', [AmericanFootballController::class, 'websocketAmericanFootball'])->name('websocket-americanfootball')->middleware(EnsureFixtureAccess::class);
});

Route::prefix('basketball')->name('basketball.')->group(function () {
    Route::get('/', [BasketballController::class, 'basketball'])->name('home')->middleware(EnsureFixtureAccess::class);
    Route::get('matches/{matchId}', [BasketballController::class, 'matchDetail'])->name('matches.show');
    Route::get('market-activity', [BasketballController::class, 'marketActivity'])->name('market-activity');
    Route::post('filter-basketball', [BasketballController::class, 'filterBasketball'])->name('filter-basketball')->middleware(EnsureFixtureAccess::class);
    Route::post('websocket-basketball', [BasketballController::class, 'websocketBasketball'])->name('websocket-basketball')->middleware(EnsureFixtureAccess::class);
});

Route::prefix('tennis')->name('tennis.')->group(function () {
    Route::get('/', [TennisController::class, 'tennis'])->name('home')->middleware(EnsureFixtureAccess::class);
    Route::get('matches/{matchId}', [TennisController::class, 'matchDetail'])->name('matches.show');
    Route::get('market-activity', [TennisController::class, 'marketActivity'])->name('market-activity');
    Route::post('filter-tennis', [TennisController::class, 'filterTennis'])->name('filter-tennis')->middleware(EnsureFixtureAccess::class);
    Route::post('websocket-tennis', [TennisController::class, 'websocketTennis'])->name('websocket-tennis')->middleware(EnsureFixtureAccess::class);
    Route::get('get-cache-store-data', [TennisController::class, 'getCacheStoreData'])->middleware(EnsureFixtureAccess::class);
});

Route::prefix('greyhounds')->name('greyhounds.')->group(function () {
    Route::get('/', [GreyhoundsController::class, 'greyhounds'])->name('home')->middleware(EnsureFixtureAccess::class);
    Route::get('matches/{matchId}', [GreyhoundsController::class, 'matchDetail'])->name('matches.show');
    Route::get('market-activity', [GreyhoundsController::class, 'marketActivity'])->name('market-activity');
    Route::post('filter-greyhounds', [GreyhoundsController::class, 'filterGreyhounds'])->name('filter-greyhounds')->middleware(EnsureFixtureAccess::class);
    Route::post('websocket-greyhounds', [GreyhoundsController::class, 'websocketGreyhounds'])->name('websocket-greyhounds')->middleware(EnsureFixtureAccess::class);
});

Route::prefix('horse-racing')->name('horseracing.')->group(function () {
    Route::get('/', [HorseRacingController::class, 'horseracing'])->name('home')->middleware(EnsureFixtureAccess::class);
    Route::get('matches/{matchId}', [HorseRacingController::class, 'matchDetail'])->name('matches.show');
    Route::get('market-activity', [HorseRacingController::class, 'marketActivity'])->name('market-activity');
    Route::post('filter-horseracing', [HorseRacingController::class, 'filterHorseRacing'])->name('filter-horseracing')->middleware(EnsureFixtureAccess::class);
    Route::post('websocket-horseracing', [HorseRacingController::class, 'websocketHorseRacing'])->name('websocket-horseracing')->middleware(EnsureFixtureAccess::class);
});

Route::prefix('baseball')->name('baseball.')->group(function () {
    Route::get('/', [BaseballController::class, 'baseball'])->name('home')->middleware(EnsureFixtureAccess::class);
    Route::get('matches/{matchId}', [BaseballController::class, 'matchDetail'])->name('matches.show');
    Route::get('market-activity', [BaseballController::class, 'marketActivity'])->name('market-activity');
    Route::post('filter-baseball', [BaseballController::class, 'filterBaseball'])->name('filter-baseball')->middleware(EnsureFixtureAccess::class);
    Route::post('websocket-baseball', [BaseballController::class, 'websocketBaseball'])->name('websocket-baseball')->middleware(EnsureFixtureAccess::class);
});

Route::post('/set-timezone', function (Request $request) {
    $data = $request->timezone;
    abort_unless(in_array($data, timezone_identifiers_list(DateTimeZone::ALL_WITH_BC), true), 422);
    $request->session()->put([
        'local_timezone' => $data,
    ]);

    return response()->json([
        'timezone' => $request->session()->get('local_timezone'),
    ]);
})->name('set-timezone');

Route::get('contact-us', [ContactController::class, 'contact'])->name('contact-us');
Route::post('contact-us', [ContactController::class, 'store'])->middleware(['throttle:contact-forms', ProtectPublicForm::class.':contact'])->name('contact-us.store');
Route::middleware('auth:customers')->group(function (): void {
    Route::get('subscriptions/status', [SubscriptionController::class, 'status'])->name('subscriptions.status');
    Route::get('notifications', [NotificationController::class, 'notifications'])->name('notifications');
    Route::get('notifications/status', [NotificationController::class, 'status'])->name('notifications.status');
    Route::get('notifications/popups', [NotificationController::class, 'popups'])->name('notifications.popups');
    Route::patch('notifications', [NotificationController::class, 'update'])->name('notifications.update');
    Route::post('notifications/telegram/connect', [NotificationController::class, 'connect'])->middleware('throttle:5,1')->name('notifications.connect');
    Route::delete('notifications/telegram', [NotificationController::class, 'disconnect'])->name('notifications.disconnect');
    Route::post('notifications/telegram/test', [NotificationController::class, 'test'])->middleware('throttle:3,1')->name('notifications.test');
});
Route::post('notifications/telegram/webhook', [NotificationController::class, 'webhook'])
    ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, CustomerAuthService::class, PreventRequestForgery::class]);
Route::post('notifications/telegram/source', [NotificationController::class, 'source'])
    ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, CustomerAuthService::class, PreventRequestForgery::class]);
Route::post('notifications/telegram/ltd-preview', function (Request $request) {
    $alerts = app('App\Services\AlertService');
    abort_unless(app()->environment('local', 'staging'), 404);
    $secret = config('services.telegram.source_secret');
    abort_unless(config('services.telegram.enabled') && filled($secret)
        && hash_equals($secret, (string) $request->header('X-BF-Source-Secret')), 403);

    $data = $request->validate([
        'text' => ['sometimes', 'required', 'string', 'max:8192'],
        'reply_text' => ['nullable', 'string', 'max:8192'],
    ]);

    if (! isset($data['text'])) {
        $fixture = app('App\Models\FootballMatch')->newQuery()
            ->where('result_status', 'Live')
            ->whereBetween('start_timestamp', [time() - 45 * 60, time()])
            ->latest('start_timestamp')
            ->first();

        if ($fixture === null) {
            return response()->json([
                'accepted' => false,
                'message' => 'No recent live fixture found. Supply source text to test manually.',
            ], 422);
        }

        $data['text'] = "Match: {$fixture->team1} vs {$fixture->team2}\nLeague: {$fixture->tournament}\nTotal. Over (0.5). 1st half";
    }

    $database = app('db');
    $database->beginTransaction();

    try {
        $id = $alerts->source([
            ...$data,
            'source' => config('services.telegram.source_channel'),
            'message_id' => random_int(1, PHP_INT_MAX),
            'sent_at' => time(),
        ]);
        if ($id === null) {
            return response()->json([
                'accepted' => false,
                'message' => 'Source text did not pass parsing, fixture matching, or alert validation.',
            ], 422);
        }

        $payload = json_decode($database->table('alerts')->where('id', $id)->value('payload'), true, flags: JSON_THROW_ON_ERROR);

        return response()->json([
            'accepted' => true,
            'type' => $payload['alert_type'],
            'match_id' => $payload['match_id'],
            'telegram_preview' => $alerts->text($payload),
        ]);
    } finally {
        $database->rollBack();
    }
})->middleware('throttle:5,1')
    ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, CustomerAuthService::class, PreventRequestForgery::class])
    ->name('notifications.telegram.ltd-preview');
Route::get('subscriptions', [SubscriptionController::class, 'subscriptions'])->name('subscriptions');
Route::get('subscriptions-details', [SubscriptionController::class, 'getSubscriptions'])->name('checkout-single');
Route::get('/guides/feature-request', [FeatureRequestController::class, 'featureRequest'])->name('feature-request');
Route::post('/guides/feature-request', [FeatureRequestController::class, 'featureRequest'])->middleware(['throttle:contact-forms', ProtectPublicForm::class.':contact'])->name('feature-request.store');
Route::get('/guides/disclaimer', [StaticPageController::class, 'disclaimer'])->name('disclaimer');
Route::get('/guides/privacy-policy', [StaticPageController::class, 'privacyPolicy'])->name('privacy-policy');
Route::get('/guides/terms-of-service', [StaticPageController::class, 'termsOfService'])->name('terms-of-service');
Route::get('/guides/refund-policy', [StaticPageController::class, 'refundPolicy'])->name('refund-policy');
Route::get('/guides/faq', [StaticPageController::class, 'faq'])->name('faq');
Route::get('/guides/manifesto', [StaticPageController::class, 'manifesto'])->name('manifesto');
Route::get('/guides/filter-guide', [StaticPageController::class, 'filterGuide'])->name('filter-guide');
Route::get('/guides/market-vectors/{locale}', [MarketVectorsGuideController::class, 'index'])->whereIn('locale', ['en', 'ka'])->name('market-vectors-guide');
Route::get('/guides/market-activity-guide', [StaticPageController::class, 'marketActivityGuide'])->name('market-activity-guide');
Route::get('/guides/pinnacle-odds-drops-guide', [StaticPageController::class, 'pinnacleOddsDropsGuide'])->name('pinnacle-odds-drops-guide');

require __DIR__.'/admin.php';

Route::middleware('auth:customers')->group(function (): void {
    Route::post('subscriptions/{plan}/checkout', [SubscriptionPaymentController::class, 'checkout'])->middleware('throttle:10,1')->name('subscriptions.checkout');
    Route::get('subscriptions/payment/return', [SubscriptionPaymentController::class, 'returned'])->name('subscriptions.return');
    Route::post('subscriptions/{subscription}/cancel', [SubscriptionPaymentController::class, 'cancel'])->middleware('throttle:10,1')->name('subscriptions.cancel');
});
Route::post('subscriptions/payments/webhooks/{gateway}', [SubscriptionPaymentController::class, 'webhook'])->name('subscriptions.webhook');

Route::post('subscriptions/payment/return', [SubscriptionPaymentController::class, 'returnedPost'])
    ->withoutMiddleware([PreventRequestForgery::class, StartSession::class, ShareErrorsFromSession::class, CustomerAuthService::class]);

Route::get('get-cache-data/{cacheKey}', function ($cacheKey) {
    $cachedData = Redis::get($cacheKey);

    $matches = $cachedData === null ? null : json_decode($cachedData, true);
    if ($matches) {
        foreach ($matches as $match) {
            dump($match);
        }
    }
})->middleware(AuthMiddleware::class)->name('get-cache-data');

Route::get('/open-chart', BetfairChartController::class)->name('betfair.chart');
