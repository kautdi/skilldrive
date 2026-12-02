<?php

use App\Drive\Drive;
use App\Drive\StorageManager;
use App\Http\Controllers\{AccountController, ContentController, NodeController, ShareController, UploadController};
use Illuminate\Auth\Events\Verified;
use Illuminate\Foundation\Auth\EmailVerificationRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

Route::pattern('id', '[0-9a-fA-F-]{36}');
Route::pattern('share', '[0-9a-fA-F-]{36}');
Route::pattern('token', '[A-Za-z0-9]{48}');

Route::get('/reset-password/{token}', fn () => abort(404))->name('password.reset')->where('token', '[A-Za-z0-9]+');
Route::get('/api/v1/auth/verify/{id}/{hash}', function (EmailVerificationRequest $request) {
    if ($request->user()->markEmailAsVerified()) {
        event(new Verified($request->user()));
    }
    return redirect('/drive');
})->middleware(['auth:sanctum', 'signed', 'throttle:6,1'])->whereNumber('id')->name('verification.verify');

Route::prefix('api/v1')->group(function () {
    Route::prefix('auth')->group(function () {
        Route::post('register', [AccountController::class, 'register'])->middleware('throttle:8,1');
        Route::post('login', [AccountController::class, 'login'])->middleware('throttle:12,1');
        Route::post('forgot', [AccountController::class, 'forgot'])->middleware('throttle:5,1');
        Route::post('reset', [AccountController::class, 'reset'])->middleware('throttle:5,1');
        Route::middleware('auth:sanctum')->group(function () {
            Route::get('me', [AccountController::class, 'profile']);
            Route::patch('me', [AccountController::class, 'update']);
            Route::post('logout', [AccountController::class, 'logout']);
            Route::post('verify/send', function (Request $request) {
                if (!$request->user()->hasVerifiedEmail()) {
                    $request->user()->sendEmailVerificationNotification();
                }
                return response()->noContent();
            })->middleware('throttle:3,1');
        });
    });
    Route::prefix('public/{token}')->middleware('throttle:40,1')->group(function () {
        Route::get('/', [ShareController::class, 'show']);
        Route::post('unlock', [ShareController::class, 'unlock'])->middleware('throttle:8,1');
        Route::get('download', [ShareController::class, 'download']);
    });

    $account = app()->environment('local', 'testing') ? ['auth:sanctum'] : ['auth:sanctum', 'verified'];
    Route::middleware($account)->group(function () {
        Route::get('nodes', [NodeController::class, 'index']);
        Route::post('folders', [NodeController::class, 'create']);
        Route::get('search', [NodeController::class, 'search']);
        Route::get('trash', [NodeController::class, 'trash']);
        Route::delete('trash/{id}', [NodeController::class, 'purge']);
        Route::get('nodes/{id}', [NodeController::class, 'show']);
        Route::patch('nodes/{id}', [NodeController::class, 'update']);
        Route::delete('nodes/{id}', [NodeController::class, 'remove']);
        Route::post('nodes/{id}/restore', [NodeController::class, 'restore']);
        Route::get('nodes/{id}/download', [ContentController::class, 'download']);
        Route::get('nodes/{id}/preview', [ContentController::class, 'preview']);
        Route::get('nodes/{id}/share-links', [ShareController::class, 'index']);
        Route::post('nodes/{id}/share-links', [ShareController::class, 'create']);
        Route::delete('nodes/{id}/share-links/{share}', [ShareController::class, 'revoke']);
        Route::get('uploads', [UploadController::class, 'index']);
        Route::post('uploads', [UploadController::class, 'create'])->middleware('throttle:45,1');
        Route::get('uploads/{id}', [UploadController::class, 'show']);
        Route::put('uploads/{id}/chunks/{index}', [UploadController::class, 'chunk'])->where('index', '[0-9]{1,5}');
        Route::post('uploads/{id}/complete', [UploadController::class, 'complete']);
        Route::delete('uploads/{id}', [UploadController::class, 'cancel']);
        Route::get('admin/{page}', function (Request $request, string $page, StorageManager $storage) {
            abort_unless($request->user()->is_admin, 403, 'Доступ только для администратора.');
            $providers = $storage->health();
            if ($page === 'providers') {
                return $providers;
            }
            return [
                'providers' => $providers, 'mode' => config('drive.driver'),
                'users' => DB::table('users')->count(), 'logical_bytes' => DB::table('drive_nodes')->sum('size'),
                'physical_bytes' => DB::table('drive_chunks')->sum(DB::raw('(size + 28) * ((CASE WHEN telegram IS NULL THEN 0 ELSE 1 END) + (CASE WHEN discord IS NULL THEN 0 ELSE 1 END))')),
                'pending' => DB::table('drive_uploads')->where('status', 'uploading')->count(),
                'cleanup' => DB::table('drive_uploads')->where('status', 'purging')->count(),
                'degraded' => DB::table('drive_uploads')->where('status', 'degraded')->count(),
                'audit' => DB::table('drive_audit')->latest('id')->limit(20)->get(),
            ];
        })->whereIn('page', ['providers', 'health'])->middleware('throttle:10,1');
    });
});
