<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SecurityProtection
{
    public function handle(Request $request, Closure $next): Response
    {
        // 1. Chỉ chấp nhận các HTTP method thông dụng
        if (!in_array($request->method(), [
            'GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS', 'HEAD'
        ], true)) {
            abort(405);
        }

        // 2. Chặn truy cập các đường dẫn nhạy cảm
        $path = strtolower($request->getPathInfo());

        $blockedPaths = [
            '/.env',
            '/.git',
            '/.svn',
            '/composer.json',
            '/composer.lock',
            '/vendor/',
            '/storage/logs/',
            '/phpinfo.php',
            '/wp-admin',
            '/wp-login.php',
        ];

        foreach ($blockedPaths as $blocked) {
            if (
                $path === $blocked ||
                str_starts_with($path, rtrim($blocked, '/') . '/')
            ) {
                abort(404);
            }
        }

        // 3. Giới hạn request body
        $contentLength = (int) $request->server('CONTENT_LENGTH', 0);

        $maxRequestSize = 50 * 1024 * 1024; // 50 MB

        if ($contentLength > $maxRequestSize) {
            abort(413);
        }

        // 5. Chặn một số dấu hiệu path traversal
        $rawPath = $request->getRequestUri();

        if (preg_match('/(?:\.\.\/|%2e%2e%2f|%252e%252e)/i', $rawPath)) {
            abort(403);
        }

        return $next($request);
    }
}
