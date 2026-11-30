<?php

declare(strict_types=1);

namespace Dayal\PageRouter;

use InvalidArgumentException;
use RuntimeException;

final class Router
{
    private string $pagesDirectory;

    /** @var list<string> */
    private array $sections;

    /**
     * @param array<int, string> $sections URL prefixes whose pages live in
     *                                     page/<section>/ (e.g. admin, agent).
     * @param string|null $pagesDirectory Absolute or relative path to the
     *                                    project's page directory.
     */
    public function __construct(array $sections = [], ?string $pagesDirectory = null)
    {
        $this->pagesDirectory = $this->resolvePagesDirectory($pagesDirectory);
        $this->sections = $this->normalizeSections($sections);
    }

    /**
     * Resolve the current request and include its PHP page.
     *
     * Examples:
     *   /                 -> page/index.php
     *   /about            -> page/about.php
     *   /admin            -> page/admin/index.php
     *   /admin/users      -> page/admin/users.php
     *   /agent/profile    -> page/agent/profile.php
     *
     * A section's 404.php is used for missing pages within that section.
     * Otherwise page/404.php is used.
     */
    public function dispatch(): void
    {
        $requestUri = $_SERVER['REQUEST_URI'] ?? '/';
        $path = parse_url($requestUri, PHP_URL_PATH);

        if (!is_string($path)) {
            $this->renderNotFound($this->pagesDirectory);
            return;
        }

        $path = trim(rawurldecode($path), '/');

        if ($path === '') {
            $relativePath = 'index';
            $targetDirectory = $this->pagesDirectory;
            $notFoundDirectory = $this->pagesDirectory;
        } else {
            $segments = explode('/', $path);

            // Reject empty, dot, dot-dot and unexpected path segments.
            foreach ($segments as $segment) {
                if (
                    $segment === '' ||
                    $segment === '.' ||
                    $segment === '..' ||
                    !preg_match('/\A[a-zA-Z0-9_-]+\z/', $segment)
                ) {
                    $this->renderNotFound($this->pagesDirectory);
                    return;
                }
            }

            $firstSegment = $segments[0];

            if (in_array($firstSegment, $this->sections, true)) {
                $targetDirectory = $this->pagesDirectory . DIRECTORY_SEPARATOR . $firstSegment;
                $notFoundDirectory = $targetDirectory;

                $remainingSegments = array_slice($segments, 1);
                $relativePath = $remainingSegments === []
                    ? 'index'
                    : implode('/', $remainingSegments);
            } else {
                $targetDirectory = $this->pagesDirectory;
                $notFoundDirectory = $this->pagesDirectory;
                $relativePath = implode('/', $segments);
            }
        }

        $candidate = $targetDirectory . DIRECTORY_SEPARATOR
            . str_replace('/', DIRECTORY_SEPARATOR, $relativePath) . '.php';

        $realTargetDirectory = realpath($targetDirectory);
        $realFile = realpath($candidate);

        // Ensure both the directory and resolved file exist, and that the
        // resolved file remains inside the intended page directory.
        if (
            $realTargetDirectory !== false &&
            $realFile !== false &&
            is_file($realFile) &&
            $this->isInsideDirectory($realFile, $realTargetDirectory)
        ) {
            include $realFile;
            return;
        }

        $this->renderNotFound($notFoundDirectory);
    }

    private function resolvePagesDirectory(?string $pagesDirectory): string
    {
        if ($pagesDirectory === null) {
            // Assumes the front controller (index.php) is in the project root.
            $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? getcwd() . '/index.php';
            $projectRoot = dirname($scriptFilename);
            $pagesDirectory = $projectRoot . DIRECTORY_SEPARATOR . 'page';
        }

        $realPath = realpath($pagesDirectory);

        if ($realPath === false || !is_dir($realPath)) {
            throw new RuntimeException(
                'Pages directory does not exist: ' . $pagesDirectory
            );
        }

        return rtrim($realPath, DIRECTORY_SEPARATOR);
    }

    /**
     * @param array<int, string> $sections
     * @return list<string>
     */
    private function normalizeSections(array $sections): array
    {
        $normalized = [];

        foreach ($sections as $section) {
            if (!is_string($section)) {
                throw new InvalidArgumentException('Every section name must be a string.');
            }

            $section = trim($section);

            // Section names are single URL path segments only.
            if (!preg_match('/\A[a-zA-Z0-9_-]+\z/', $section)) {
                throw new InvalidArgumentException(
                    'Invalid section name: ' . $section
                );
            }

            if (!in_array($section, $normalized, true)) {
                $normalized[] = $section;
            }
        }

        return $normalized;
    }

    private function isInsideDirectory(string $file, string $directory): bool
    {
        $directory = rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

        return str_starts_with($file, $directory);
    }

    private function renderNotFound(string $directory): void
    {
        $custom404 = realpath($directory . DIRECTORY_SEPARATOR . '404.php');

        if (
            $custom404 !== false &&
            is_file($custom404) &&
            $this->isInsideDirectory($custom404, $directory)
        ) {
            http_response_code(404);
            include $custom404;
            return;
        }

        $global404 = realpath($this->pagesDirectory . DIRECTORY_SEPARATOR . '404.php');

        http_response_code(404);

        if (
            $global404 !== false &&
            is_file($global404) &&
            $this->isInsideDirectory($global404, $this->pagesDirectory)
        ) {
            include $global404;
            return;
        }

        echo '404 - Page Not Found';
    }
}
