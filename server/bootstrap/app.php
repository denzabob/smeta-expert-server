<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Auth\AuthenticationException;  // ← Обязательно импортируйте
use Illuminate\Http\Request;                  // ← Для типа Request
use Illuminate\Routing\Middleware\SubstituteBindings;
use App\Domain\PriceIndices\Http\Middleware\EnsurePriceIndicesAccess;
use App\Domain\PriceIndices\Http\Middleware\EnsurePriceIndicesUserAccess;
use App\Domain\PriceIndices\Application\Support\PublicPriceIndexUrl;
use App\Http\Middleware\Authenticate;
use App\Http\Middleware\EnforceSingleSession;
use App\Http\Middleware\EnsureServiceConsoleAccess;
use App\Services\Expert\ExpertStorageException;
use App\Services\Storage\ObjectStorageException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        // Trust the nginx reverse proxy so that X-Forwarded-Proto: https is respected.
        // Without this, Laravel ignores the forwarded scheme and sees all requests as http://,
        // which breaks ValidateSignature on the email verification route (403 on link click).
        $middleware->trustProxies(at: '*');

        $middleware->statefulApi();  // ← Должно быть уже добавлено ранее

        // Используем кастомный auth-мидлвар, чтобы API не пытался редиректить на login.
        $middleware->alias([
            'auth' => Authenticate::class,
            'price_indices.access' => EnsurePriceIndicesAccess::class,
            'price_indices.user_access' => EnsurePriceIndicesUserAccess::class,
            'single_session' => EnforceSingleSession::class,
        ]);

        $middleware->prependToPriorityList(SubstituteBindings::class, EnsureServiceConsoleAccess::class);

        // Добавляем EnforceSingleSession ко всем API-запросам после auth:sanctum
        $middleware->appendToGroup('api', [
            EnforceSingleSession::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->render(function (NotFoundHttpException $e, Request $request) {
            if ($request->getHost() !== config('price_indices.public_host')
                || ! in_array($request->method(), ['GET', 'HEAD'], true)
                || $request->is('api', 'api/*')
                || $request->expectsJson()) {
                return null;
            }

            return response()->view('price-indices.public.not-found', [
                'urls' => app(PublicPriceIndexUrl::class),
                'title' => 'Страница не найдена | ПРИЗМА Индексы',
                'description' => 'Запрошенная страница не найдена. Вернитесь в каталог индексов цен Росстата.',
                'robots' => 'noindex,follow',
            ], 404, $e->getHeaders());
        });

        $exceptions->render(function (\App\Services\Storage\StorageQuotaException $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                $response = $e->toApiResponse();
                return response()->json($response['body'], $response['status']);
            }
            return null;
        });
        $exceptions->render(function (AuthenticationException $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'message' => 'Unauthenticated.'
                ], 401);
            }

            // Опционально: для web-роутов редирект на login, если у вас есть web-часть
            // return redirect()->guest(route('login'));
        });

        $exceptions->render(function (ExpertStorageException $e, Request $request) {
            if (! $request->is('api/*') && ! $request->expectsJson()) {
                return null;
            }

            $notFound = $e->failureCode === ExpertStorageException::FILE_NOT_FOUND;

            return response()->json([
                'code' => $e->failureCode,
                'message' => $notFound
                    ? 'Файл материала не найден.'
                    : 'Хранилище материалов временно недоступно.',
            ], $notFound ? 404 : 503);
        });

        $exceptions->render(function (ObjectStorageException $e, Request $request) {
            if (! $request->is('api/*') && ! $request->expectsJson()) {
                return null;
            }

            $notFound = $e->failureCode === ObjectStorageException::FILE_NOT_FOUND;

            return response()->json([
                'code' => $e->failureCode,
                'message' => $notFound
                    ? 'Файл не найден в хранилище.'
                    : 'Хранилище файлов временно недоступно.',
            ], $notFound ? 404 : 503);
        });
    })->create();
