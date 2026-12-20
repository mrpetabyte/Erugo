<?php

namespace App\Http\Controllers;

use App\Support\ApiTokens;
use App\Support\AuthTokens;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use App\Models\File;
use App\Models\UploadSession;
use App\Utils\FileHelper;
use PHPOpenSourceSaver\JWTAuth\Exceptions\JWTException;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use App\Services\SettingsService;

class TusdHooksController extends Controller
{
    /**
     * Handle incoming tusd hook requests
     * tusd sends different hook types: pre-create, post-create, post-receive, post-finish, post-terminate
     *
     * Security: This endpoint should only be called by the tusd process.
     * We check the source IP and require the TUSD_HOOK_SECRET key.
     */
    public function handleHook(Request $request)
    {
        // Security: Verify request is from internal network (tusd process)
        $clientIp = $request->ip();
        $allowedNetworks = [
            '172.', // Docker bridge networks
            '10.',  // Private network
            '192.168.', // Private network
            '127.0.0.1', // Localhost IPv4
            '::1', // Localhost IPv6
        ];

        $isAllowed = false;
        foreach ($allowedNetworks as $network) {
            if (str_starts_with($clientIp, $network)) {
                $isAllowed = true;
                break;
            }
        }

        if (!$isAllowed) {
            Log::warning('tusd hook rejected: unauthorized source IP', [
                'ip' => $clientIp
            ]);
            return response()->json(['ok' => false, 'message' => 'Forbidden'], 403);
        }

        // The IP check alone is not enough, because Docker's port mapping can
        // make outside clients arrive from a 172.x address. Every hook call
        // must also carry TUSD_HOOK_SECRET. The bundled tusd sends it as the
        // password in its hook URL (http://tusd:<key>@127.0.0.1/...), which
        // reaches us as HTTP basic auth. A proxy can send a Hook-Secret header
        // instead. With no key configured, every hook call is refused.
        $hookSecret = (string) config('services.tusd.hook_secret');
        $providedSecret = (string) ($request->getPassword() ?? $request->header('Hook-Secret'));
        if ($hookSecret === '' || !hash_equals($hookSecret, $providedSecret)) {
            Log::warning('tusd hook rejected: missing or invalid hook key');
            return response()->json(['ok' => false, 'message' => 'Forbidden'], 403);
        }

        $payload = $request->all();
        // Hook type is in the payload's Type field, not in headers
        $hookName = $payload['Type'] ?? null;

        Log::debug('tusd hook received', [
            'hook' => $hookName
        ]);

        switch ($hookName) {
            case 'pre-create':
                return $this->preCreate($request, $payload);
            case 'post-create':
                return $this->postCreate($request, $payload);
            case 'post-finish':
                return $this->postFinish($request, $payload);
            case 'post-terminate':
                return $this->postTerminate($request, $payload);
            default:
                // Other hooks (post-receive) - just acknowledge
                return response()->json(['ok' => true]);
        }
    }

    /**
     * Pre-create hook: Validate JWT, check user permissions, and enforce max upload size
     * Note: Upload ID is not available yet at this stage
     */
    protected function preCreate(Request $request, array $payload)
    {
        try {
            // Extract authorization header from the upload request metadata
            $authHeader = $payload['Event']['HTTPRequest']['Header']['Authorization'][0] ?? null;

            if (!$authHeader) {
                Log::warning('tusd pre-create: No authorization header');
                return $this->rejectUpload(401, 'Unauthorized: No authorization header');
            }

            // Extract token from "Bearer <token>"
            $token = str_replace('Bearer ', '', $authHeader);

            // Validate the JWT, or the personal API token
            $user = $this->userFromToken($token);

            if (!$user) {
                Log::warning('tusd pre-create: Invalid token');
                return $this->rejectUpload(401, 'Unauthorized: Invalid token');
            }

            $upload = $payload['Event']['Upload'] ?? [];
            $isPartial = $upload['IsPartial'] ?? false;
            $fileSize = $upload['Size'] ?? 0;
            $metadata = $upload['MetaData'] ?? [];

            // An upload must say how big it is up front. With a deferred
            // length tusd reports a size of 0 here, which would get past
            // every size check below.
            if (!empty($upload['SizeIsDeferred'])) {
                Log::warning('tusd pre-create: Deferred upload length refused', [
                    'user_id' => $user->id,
                ]);
                return $this->rejectUpload(400, 'The upload size must be given when the upload starts');
            }

            // With parallel uploads the browser sends a file as several partial
            // uploads, then asks tusd to join them into a final upload. tusd
            // doesn't check who owns the partials, so make sure they are all
            // this user's before letting the final upload go ahead.
            $partialIds = [];
            if (!empty($upload['IsFinal'])) {
                $rawPartialIds = $upload['PartialUploads'] ?? null;
                $partialIds = $this->partialUploadIds($upload);
                if (
                    !is_array($rawPartialIds)
                    || empty($rawPartialIds)
                    || count($partialIds) !== count($rawPartialIds)
                    || !$this->partialUploadsBelongTo($user->id, $partialIds)
                ) {
                    Log::warning('tusd pre-create: Final upload refers to invalid or unowned partial uploads', [
                        'user_id' => $user->id,
                        'partial_uploads' => $rawPartialIds
                    ]);
                    return $this->rejectUpload(403, 'Forbidden');
                }
            }

            $settingsService = app(SettingsService::class);
            $maxUploadSize = $settingsService->getMaxUploadSize();

            if ($maxUploadSize) {
                // For partial uploads (created by parallel/concatenated uploads) tusd
                // only reports the size of this single part. The full file size is sent
                // by the client in the upload metadata so the per-file limit can be
                // enforced before all parts have been transferred.
                $effectiveSize = $fileSize;
                if ($isPartial && isset($metadata['filesize']) && is_numeric($metadata['filesize'])) {
                    $effectiveSize = (int) $metadata['filesize'];
                }

                // Check individual file size
                if ($effectiveSize > $maxUploadSize) {
                    $maxSizeFormatted = $this->formatBytes($maxUploadSize);
                    Log::warning('tusd pre-create: File exceeds max upload size', [
                        'user_id' => $user->id,
                        'file_size' => $effectiveSize,
                        'max_size' => $maxUploadSize
                    ]);
                    return $this->rejectUpload(413, "File size exceeds maximum allowed size of {$maxSizeFormatted}");
                }

                // Check cumulative size of all staged uploads for this user.
                // This prevents malicious users from bypassing frontend validation
                // by uploading multiple files that together exceed the limit.
                //
                // Skip cumulative check for individual partial uploads (the final
                // concatenated upload reports the full file size and excludes its
                // own partials so bytes are never counted twice). Other uploads
                // still count active partial sessions toward the user's quota.
                if (!$isPartial) {
                    $pendingUploadsSize = UploadSession::where('user_id', $user->id)
                        ->whereIn('status', ['pending', 'complete', 'partial'])
                        ->whereNotIn('upload_id', $partialIds)
                        ->sum('filesize');

                    $totalSizeAfterUpload = $pendingUploadsSize + $effectiveSize;

                    if ($totalSizeAfterUpload > $maxUploadSize) {
                        $maxSizeFormatted = $this->formatBytes($maxUploadSize);
                        $currentSizeFormatted = $this->formatBytes($pendingUploadsSize);

                        Log::warning('tusd pre-create: Cumulative upload size exceeds max', [
                            'user_id' => $user->id,
                            'file_size' => $effectiveSize,
                            'pending_size' => $pendingUploadsSize,
                            'total_would_be' => $totalSizeAfterUpload,
                            'max_size' => $maxUploadSize
                        ]);

                        // Only reject this upload. Do NOT delete the user's other
                        // staged uploads here: destroying them used to kill entire
                        // in-progress batches. Stale uploads expire via maintainDb.
                        return $this->rejectUpload(413, "Total upload size would exceed maximum allowed size of {$maxSizeFormatted}. Current staged uploads: {$currentSizeFormatted}.");
                    }
                } else {
                    // Cap cumulative active partial bytes per user so abandoned
                    // partial uploads cannot exhaust disk before cleanup runs.
                    $pendingPartialsSize = UploadSession::where('user_id', $user->id)
                        ->where('status', 'partial')
                        ->sum('filesize');

                    if ($pendingPartialsSize + $fileSize > $maxUploadSize) {
                        $maxSizeFormatted = $this->formatBytes($maxUploadSize);
                        Log::warning('tusd pre-create: Cumulative partial upload size exceeds max', [
                            'user_id' => $user->id,
                            'part_size' => $fileSize,
                            'pending_partials_size' => $pendingPartialsSize,
                            'max_size' => $maxUploadSize,
                        ]);
                        return $this->rejectUpload(413, "Total partial upload size would exceed maximum allowed size of {$maxSizeFormatted}.");
                    }
                }
            }

            Log::info('tusd pre-create: Upload authorized', [
                'user_id' => $user->id,
                'file_size' => $fileSize
            ]);

            return response()->json(['ok' => true]);

        } catch (JWTException $e) {
            // Invalid or expired token - reject cleanly. Retrying would never succeed.
            Log::warning('tusd pre-create: JWT error', [
                'error' => $e->getMessage()
            ]);
            return $this->rejectUpload(401, 'Unauthorized: ' . $e->getMessage());

        } catch (\Exception $e) {
            // Unexpected internal error: respond with non-2XX so tusd treats this as
            // an internal hook failure (hook is retried, then a 500 is sent to the
            // client which tus clients may retry - appropriate for transient errors).
            Log::error('tusd pre-create error', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            return response()->json([
                'ok' => false,
                'message' => 'Internal error while validating upload'
            ], 500);
        }
    }

    /**
     * The user an upload belongs to. The browser sends its session token. A
     * script sends a personal API token, which needs the shares:create scope
     * and goes through the same account checks as on /api/v1.
     */
    private function userFromToken(?string $token): ?\App\Models\User
    {
        if (ApiTokens::looksLikeToken($token)) {
            return ApiTokens::userForUpload($token);
        }

        return AuthTokens::userFromToken($token);
    }

    /**
     * Build a hook response that rejects the upload with a meaningful error.
     *
     * tusd only honours hook responses with a 2XX status code; a non-2XX hook
     * response is treated as an internal hook failure and surfaced to the client
     * as a generic 500 (which tus clients blindly retry without ever showing the
     * real reason). Returning 200 with RejectUpload + HTTPResponse makes tusd
     * forward the given status and body to the client immediately instead.
     */
    private function rejectUpload(int $status, string $message)
    {
        return response()->json([
            'HTTPResponse' => [
                'StatusCode' => $status,
                'Body' => json_encode(['message' => $message]),
                'Header' => [
                    'Content-Type' => 'application/json',
                ],
            ],
            'RejectUpload' => true,
        ]);
    }

    /**
     * Post-create hook: Create upload session after tusd has assigned an ID
     */
    protected function postCreate(Request $request, array $payload)
    {
        try {
            $upload = $payload['Event']['Upload'] ?? [];

            // Extract authorization header to get user
            $authHeader = $payload['Event']['HTTPRequest']['Header']['Authorization'][0] ?? null;
            $token = str_replace('Bearer ', '', $authHeader);
            $user = $this->userFromToken($token);

            // Get metadata from the upload
            $metadata = $upload['MetaData'] ?? [];
            $filename = $metadata['filename'] ?? 'unknown';
            $filesize = $upload['Size'] ?? 0;
            $filetype = $metadata['filetype'] ?? 'application/octet-stream';
            $uploadId = $upload['ID'] ?? null;

            // Security: Validate upload ID is a safe hex string
            if (!$uploadId || !preg_match('/^[a-f0-9]+$/i', $uploadId)) {
                Log::warning('tusd post-create: Invalid upload ID format', [
                    'upload_id' => $uploadId
                ]);
                return response()->json(['ok' => true]);
            }

            // Create an upload session to track this upload
            $session = UploadSession::create([
                'upload_id' => $uploadId,
                'user_id' => $user->id,
                'filename' => $filename,
                'filesize' => $filesize,
                'filetype' => $filetype,
                'total_chunks' => 1, // tusd handles chunking internally
                'chunks_received' => 0,
                // Partial uploads are only kept to check ownership and size
                // until the final upload joins them. They never become files.
                'status' => !empty($payload['Event']['Upload']['IsPartial']) ? 'partial' : 'pending'
            ]);

            Log::info('tusd post-create: Upload session created', [
                'user_id' => $user->id,
                'upload_id' => $uploadId,
                'filename' => $filename
            ]);

            return response()->json(['ok' => true]);

        } catch (\Exception $e) {
            Log::error('tusd post-create error', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            return response()->json(['ok' => true]); // Don't fail the upload
        }
    }

    /**
     * Post-finish hook: Create File record in database after upload completes
     */
    protected function postFinish(Request $request, array $payload)
    {
        try {
            $upload = $payload['Event']['Upload'] ?? [];

            // Partial uploads (from parallel/concatenated uploads) are not tracked
            // as upload sessions (see postCreate), so there is nothing to do. Skipping
            // them here also avoids creating orphaned File records for partial data.
            if ($upload['IsPartial'] ?? false) {
                return response()->json(['ok' => true]);
            }

            $uploadId = $upload['ID'] ?? null;

            // Security: Validate upload ID is a safe hex string (tusd generates 32-char hex IDs)
            if (!$uploadId || !preg_match('/^[a-f0-9]+$/i', $uploadId)) {
                Log::warning('tusd post-finish: Invalid upload ID format', [
                    'upload_id' => $uploadId
                ]);
                return response()->json(['ok' => true]);
            }

            $metadata = $upload['MetaData'] ?? [];
            $filename = $metadata['filename'] ?? 'unknown';
            $filesize = $upload['Size'] ?? 0;
            $filetype = $metadata['filetype'] ?? 'application/octet-stream';
            $isBundle = ($metadata['isBundle'] ?? 'false') === 'true';

            // Find the upload session
            // For very small/fast uploads, post-finish may arrive before post-create completes
            // So we retry a few times with a small delay
            $session = null;
            $maxRetries = 10;
            for ($attempt = 0; $attempt < $maxRetries; $attempt++) {
                $session = UploadSession::where('upload_id', $uploadId)->first();
                if ($session) {
                    break;
                }
                if ($attempt < $maxRetries - 1) {
                    usleep(100000); // 100ms
                }
            }

            if (!$session) {
                Log::warning('tusd post-finish: Upload session not found after retries', [
                    'upload_id' => $uploadId,
                    'attempts' => $maxRetries
                ]);
                return response()->json(['ok' => true]);
            }

            // tusd copies partial uploads into the final upload but leaves the
            // partials on disk, so remove them now the final file exists.
            if (!empty($payload['Event']['Upload']['IsFinal'])) {
                $this->deletePartialUploads($session->user_id, $this->partialUploadIds($payload['Event']['Upload']));
            }

            // Handle bundle uploads differently
            if ($isBundle) {
                return $this->handleBundleUpload($uploadId, $session, $metadata);
            }

            // Sanitize filename for storage
            $sanitizedFilename = FileHelper::sanitizeFilename($filename);

            // Create file record
            $file = File::create([
                'name'          => $sanitizedFilename,
                'original_name' => $filename,
                'type'          => $filetype,
                'size'          => $filesize,
                'temp_path'     => 'uploads/' . $uploadId, // Path relative to storage/app
                'storage_id'    => Str::uuid()->toString(),
            ]);

            // Update session
            $session->status = 'complete';
            $session->chunks_received = 1;
            $session->file_id = $file->id;
            $session->save();

            Log::info('tusd post-finish: File record created', [
                'file_id' => $file->id,
                'upload_id' => $uploadId,
                'filename' => $filename
            ]);

            return response()->json(['ok' => true]);

        } catch (\Exception $e) {
            Log::error('tusd post-finish error', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            return response()->json(['ok' => true]); // Don't fail the upload
        }
    }

    /**
     * Most files one bundle may hold.
     */
    private const MAX_BUNDLE_FILES = 10000;

    /**
     * Largest __erugo_manifest__.json a bundle may contain (10 MiB).
     */
    private const MAX_BUNDLE_MANIFEST_BYTES = 10485760;

    /**
     * The zip entries to unpack: the files the manifest lists that are really
     * in the zip. Null if, unpacked, they would hold more files than
     * MAX_BUNDLE_FILES or be bigger than the upload size limit.
     */
    protected function bundleEntriesToExtract(\ZipArchive $zip, array $manifestFiles): ?array
    {
        if (count($manifestFiles) > self::MAX_BUNDLE_FILES) {
            return null;
        }

        $maxUploadSize = app(SettingsService::class)->getMaxUploadSize();

        $entries = [];
        $total = 0;

        foreach ($manifestFiles as $fileInfo) {
            if (!is_array($fileInfo)) {
                continue;
            }

            $safePath = $this->sanitizeBundlePath((string) ($fileInfo['path'] ?? ''));
            if ($safePath === null || str_ends_with($safePath, '/')) {
                continue;
            }

            $stat = $zip->statName($safePath);
            if ($stat === false) {
                continue;
            }

            $total += (int) $stat['size'];
            if ($maxUploadSize && $total > $maxUploadSize) {
                return null;
            }

            $entries[] = $safePath;
        }

        return array_values(array_unique($entries));
    }

    /**
     * Remove temporary files and extraction directory after a failed bundle.
     */
    private function cleanupFailedBundle(string $bundlePath, string $extractDir): void
    {
        if (is_dir($extractDir)) {
            \Illuminate\Support\Facades\File::deleteDirectory($extractDir);
        }
        if (file_exists($bundlePath)) {
            @unlink($bundlePath);
        }
        $infoPath = $bundlePath . '.info';
        if (file_exists($infoPath)) {
            @unlink($infoPath);
        }
    }

    /**
     * Stream-extract validated bundle entries while skipping symlinks and
     * enforcing the cumulative byte limit on actual decompressed output.
     */
    private function extractBundleEntries(\ZipArchive $zip, array $entries, string $extractDir, ?int $maxUploadSize): bool
    {
        if (!is_dir($extractDir) && !mkdir($extractDir, 0755, true) && !is_dir($extractDir)) {
            return false;
        }

        $resolvedExtractDir = realpath($extractDir);
        if ($resolvedExtractDir === false) {
            return false;
        }

        $extractedBytes = 0;

        foreach ($entries as $entry) {
            if (str_ends_with($entry, '/')) {
                continue;
            }

            $opsys = 0;
            $attr = 0;
            if (
                $zip->getExternalAttributesName($entry, $opsys, $attr)
                && $opsys === \ZipArchive::OPSYS_UNIX
                && ((($attr >> 16) & 0170000) === 0120000)
            ) {
                Log::warning('tusd post-finish: Skipping symlink entry in bundle', [
                    'entry' => $entry,
                ]);
                continue;
            }

            $targetPath = $extractDir . '/' . $entry;
            $parentDir = dirname($targetPath);
            if (!is_dir($parentDir) && !mkdir($parentDir, 0755, true) && !is_dir($parentDir)) {
                return false;
            }

            $resolvedParent = realpath($parentDir);
            if (
                $resolvedParent === false
                || ($resolvedParent !== $resolvedExtractDir && !str_starts_with($resolvedParent, $resolvedExtractDir . DIRECTORY_SEPARATOR))
            ) {
                Log::warning('tusd post-finish: Skipping bundle entry escaping extraction directory', [
                    'entry' => $entry,
                ]);
                continue;
            }

            $in = $zip->getStream($entry);
            if (!is_resource($in)) {
                return false;
            }

            $out = @fopen($targetPath, 'wb');
            if (!is_resource($out)) {
                fclose($in);
                return false;
            }

            while (!feof($in)) {
                $chunk = fread($in, 65536);
                if ($chunk === false) {
                    fclose($in);
                    fclose($out);
                    return false;
                }
                if ($chunk === '') {
                    continue;
                }

                $extractedBytes += strlen($chunk);
                if ($maxUploadSize && $extractedBytes > $maxUploadSize) {
                    fclose($in);
                    fclose($out);
                    return false;
                }

                if (fwrite($out, $chunk) === false) {
                    fclose($in);
                    fclose($out);
                    return false;
                }
            }

            fclose($in);
            fclose($out);
        }

        return true;
    }

    /**
     * Handle a bundle upload - extract the zip and create File records for each file
     */
    protected function handleBundleUpload(string $uploadId, UploadSession $session, array $metadata)
    {
        $bundlePath = storage_path('app/uploads/' . $uploadId);
        $extractDir = storage_path('app/' . UploadSession::bundleExtractPath($uploadId));

        try {
            Log::info('tusd post-finish: Processing bundle upload', [
                'upload_id' => $uploadId,
                'bundle_path' => $bundlePath
            ]);

            // Open and extract the zip
            $zip = new \ZipArchive();
            $result = $zip->open($bundlePath);

            if ($result !== true) {
                Log::error('tusd post-finish: Failed to open bundle zip', [
                    'upload_id' => $uploadId,
                    'error_code' => $result
                ]);
                $this->cleanupFailedBundle($bundlePath, $extractDir);
                $session->status = 'failed';
                $session->save();
                return response()->json(['ok' => true]);
            }

            // Guard against oversized/missing manifest before loading it into memory
            $manifestStat = $zip->statName('__erugo_manifest__.json');
            if ($manifestStat === false || (int) $manifestStat['size'] > self::MAX_BUNDLE_MANIFEST_BYTES) {
                Log::error('tusd post-finish: Bundle manifest missing or too large', [
                    'upload_id' => $uploadId,
                    'manifest_size' => $manifestStat === false ? null : (int) $manifestStat['size'],
                ]);
                $zip->close();
                $this->cleanupFailedBundle($bundlePath, $extractDir);
                $session->status = 'failed';
                $session->save();
                return response()->json(['ok' => true]);
            }

            $manifestContent = $zip->getFromName('__erugo_manifest__.json', self::MAX_BUNDLE_MANIFEST_BYTES + 1);
            if ($manifestContent === false || strlen($manifestContent) > self::MAX_BUNDLE_MANIFEST_BYTES) {
                Log::error('tusd post-finish: Bundle manifest missing or exceeds byte limit', [
                    'upload_id' => $uploadId
                ]);
                $zip->close();
                $this->cleanupFailedBundle($bundlePath, $extractDir);
                $session->status = 'failed';
                $session->save();
                return response()->json(['ok' => true]);
            }

            $manifest = json_decode($manifestContent, true);
            if (!is_array($manifest) || !isset($manifest['files']) || !is_array($manifest['files'])) {
                Log::error('tusd post-finish: Invalid bundle manifest', [
                    'upload_id' => $uploadId
                ]);
                $zip->close();
                $this->cleanupFailedBundle($bundlePath, $extractDir);
                $session->status = 'failed';
                $session->save();
                return response()->json(['ok' => true]);
            }

            // Only unpack the files the manifest lists, and check their real
            // sizes first, so a small zip can't unpack into something huge.
            $entries = $this->bundleEntriesToExtract($zip, $manifest['files']);
            if ($entries === null) {
                Log::warning('tusd post-finish: Bundle refused, too large or too many files when unpacked', [
                    'upload_id' => $uploadId
                ]);
                $zip->close();
                $this->cleanupFailedBundle($bundlePath, $extractDir);
                $session->status = 'failed';
                $session->save();
                return response()->json(['ok' => true]);
            }

            $maxUploadSize = app(SettingsService::class)->getMaxUploadSize();
            if (!empty($entries)) {
                $extractedOk = $this->extractBundleEntries($zip, $entries, $extractDir, $maxUploadSize ?: null);
                if (!$extractedOk) {
                    Log::warning('tusd post-finish: Bundle extraction failed or exceeded upload size limit', [
                        'upload_id' => $uploadId
                    ]);
                    $zip->close();
                    $this->cleanupFailedBundle($bundlePath, $extractDir);
                    $session->status = 'failed';
                    $session->save();
                    return response()->json(['ok' => true]);
                }
            } elseif (!is_dir($extractDir)) {
                mkdir($extractDir, 0755, true);
            }
            $zip->close();

            // The sizes checked above come from the zip's own directory, which
            // the uploader wrote. Check what actually landed on disk as well.
            if ($maxUploadSize && $this->directorySize($extractDir) > $maxUploadSize) {
                Log::warning('tusd post-finish: Bundle refused, unpacked files exceed the upload size limit', [
                    'upload_id' => $uploadId
                ]);
                $this->cleanupFailedBundle($bundlePath, $extractDir);
                $session->status = 'failed';
                $session->save();
                return response()->json(['ok' => true]);
            }

            // Delete the manifest file from extracted directory
            $manifestPath = $extractDir . '/__erugo_manifest__.json';
            if (file_exists($manifestPath)) {
                unlink($manifestPath);
            }

            // Create File records for each file in the manifest
            $fileIds = [];
            $seenPaths = [];
            foreach ($manifest['files'] as $fileInfo) {
                if (
                    !is_array($fileInfo)
                    || !isset($fileInfo['path'], $fileInfo['originalName'])
                    || !is_string($fileInfo['path'])
                    || !is_string($fileInfo['originalName'])
                ) {
                    continue;
                }

                $filePath = $fileInfo['path'];

                // Sanitize the file path to prevent path traversal attacks
                // Remove ../ sequences and normalize path
                $safePath = $this->sanitizeBundlePath($filePath);
                if ($safePath === null || str_ends_with($safePath, '/')) {
                    Log::warning('tusd post-finish: Skipping file with dangerous path', [
                        'upload_id' => $uploadId,
                        'file_path' => $filePath
                    ]);
                    continue;
                }

                if (isset($seenPaths[$safePath])) {
                    continue;
                }
                $seenPaths[$safePath] = true;

                $extractedFilePath = $extractDir . '/' . $safePath;

                // Verify the resolved path is within the extraction directory
                $resolvedPath = realpath($extractedFilePath);
                $resolvedExtractDir = realpath($extractDir);

                if ($resolvedPath === false || $resolvedExtractDir === false ||
                    ($resolvedPath !== $resolvedExtractDir && strpos($resolvedPath, $resolvedExtractDir . DIRECTORY_SEPARATOR) !== 0)) {
                    Log::warning('tusd post-finish: Path traversal attempt in bundle', [
                        'upload_id' => $uploadId,
                        'file_path' => $filePath,
                        'resolved_path' => $resolvedPath
                    ]);
                    continue;
                }

                if (!is_file($extractedFilePath) || is_link($extractedFilePath)) {
                    Log::warning('tusd post-finish: Bundle file not found after extraction', [
                        'upload_id' => $uploadId,
                        'file_path' => $safePath
                    ]);
                    continue;
                }

                $sanitizedFilename = FileHelper::sanitizeFilename($fileInfo['originalName']);

                // Create file record - store relative path for bundle files
                $file = File::create([
                    'name'          => $sanitizedFilename,
                    'original_name' => $fileInfo['originalName'],
                    'type'          => $fileInfo['type'] ?? 'application/octet-stream',
                    // The real size on disk, not the size the manifest claims.
                    'size'          => filesize($extractedFilePath),
                    'temp_path'     => UploadSession::bundleExtractPath($uploadId) . '/' . $safePath,
                    'storage_id'    => Str::uuid()->toString(),
                ]);

                $fileIds[] = $file->id;
            }

            // Update session with bundle info
            // We store the file IDs as JSON in a special way - the first file_id points to a pseudo-record
            // and we store the actual IDs in the session metadata
            $session->status = 'complete';
            $session->chunks_received = 1;
            $session->is_bundle = true;
            $session->bundle_file_ids = json_encode($fileIds);
            $session->save();

            // Delete the original zip file to save space
            if (file_exists($bundlePath)) {
                unlink($bundlePath);
            }
            // Also delete the .info file
            $infoPath = $bundlePath . '.info';
            if (file_exists($infoPath)) {
                unlink($infoPath);
            }

            Log::info('tusd post-finish: Bundle extracted successfully', [
                'upload_id' => $uploadId,
                'file_count' => count($fileIds)
            ]);

            return response()->json(['ok' => true]);

        } catch (\Exception $e) {
            Log::error('tusd post-finish: Bundle extraction error', [
                'upload_id' => $uploadId,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            $this->cleanupFailedBundle($bundlePath, $extractDir);
            $session->status = 'failed';
            $session->save();

            return response()->json(['ok' => true]);
        }
    }

    /**
     * Post-terminate hook: Clean up when upload is cancelled
     */
    protected function postTerminate(Request $request, array $payload)
    {
        try {
            $uploadId = $payload['Event']['Upload']['ID'] ?? null;

            // Security: Validate upload ID is a safe hex string
            if (!$uploadId || !preg_match('/^[a-f0-9]+$/i', $uploadId)) {
                Log::warning('tusd post-terminate: Invalid upload ID format', [
                    'upload_id' => $uploadId
                ]);
                return response()->json(['ok' => true]);
            }

            // Find and delete the upload session
            $session = UploadSession::where('upload_id', $uploadId)->first();

            if ($session) {
                if ($session->is_bundle) {
                    $extractDir = storage_path('app/' . UploadSession::bundleExtractPath($uploadId));
                    if (is_dir($extractDir)) {
                        \Illuminate\Support\Facades\File::deleteDirectory($extractDir);
                    }
                    $bundleFileIds = $session->getBundleFileIdsArray();
                    if (!empty($bundleFileIds)) {
                        File::whereIn('id', $bundleFileIds)->whereNull('share_id')->delete();
                    }
                }

                // If a file was created, delete it
                if ($session->file_id) {
                    $file = File::find($session->file_id);
                    if ($file) {
                        $file->delete();
                    }
                }
                $session->delete();

                Log::info('tusd post-terminate: Upload session cleaned up', [
                    'upload_id' => $uploadId
                ]);
            }

            return response()->json(['ok' => true]);

        } catch (\Exception $e) {
            Log::error('tusd post-terminate error', [
                'error' => $e->getMessage()
            ]);

            return response()->json(['ok' => true]);
        }
    }

    /**
     * The IDs of the partial uploads a final upload was joined from.
     */
    private function partialUploadIds(array $upload): array
    {
        $ids = $upload['PartialUploads'] ?? [];
        if (!is_array($ids)) {
            return [];
        }

        return array_values(array_filter($ids, function ($id) {
            return is_string($id) && preg_match('/^[a-f0-9]+$/i', $id);
        }));
    }

    /**
     * Check that every partial upload belongs to the user. The post-create
     * hook that records a partial can arrive late, so wait briefly for it.
     */
    private function partialUploadsBelongTo(int $userId, array $ids): bool
    {
        if (empty($ids)) {
            return false;
        }

        $ids = array_values(array_unique($ids));
        $maxRetries = 10;
        for ($attempt = 0; $attempt < $maxRetries; $attempt++) {
            $owned = UploadSession::whereIn('upload_id', $ids)
                ->where('user_id', $userId)
                ->where('status', 'partial')
                ->count();
            if ($owned === count($ids)) {
                return true;
            }
            if ($attempt < $maxRetries - 1) {
                usleep(100000); // 100ms
            }
        }

        return false;
    }

    /**
     * Delete a user's partial uploads, both the files and their sessions.
     */
    private function deletePartialUploads(int $userId, array $ids): void
    {
        if (empty($ids)) {
            return;
        }

        $sessions = UploadSession::whereIn('upload_id', $ids)
            ->where('user_id', $userId)
            ->where('status', 'partial')
            ->get();

        foreach ($sessions as $session) {
            $uploadPath = storage_path('app/uploads/' . $session->upload_id);
            foreach ([$uploadPath, $uploadPath . '.info'] as $path) {
                if (file_exists($path)) {
                    unlink($path);
                }
            }
            $session->delete();
        }
    }

    /**
     * Sanitize a bundle file path to prevent path traversal attacks
     * Returns null if the path is dangerous and should be skipped
     */
    private function directorySize(string $dir): int
    {
        $total = 0;
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($files as $file) {
            if ($file->isFile() && !$file->isLink()) {
                $total += $file->getSize();
            }
        }

        return $total;
    }

    private function sanitizeBundlePath(string $path): ?string
    {
        // Remove null bytes first. Stripped any later, ".\0." would get past
        // the ".." check below and then turn into "..".
        $path = str_replace("\0", '', $path);

        // Normalize directory separators
        $path = str_replace('\\', '/', $path);

        // Check for dangerous patterns before sanitization
        if (strpos($path, '..') !== false) {
            return null;
        }

        // Remove leading slashes
        $path = ltrim($path, '/');

        // Clean up double slashes
        $path = preg_replace('/\/+/', '/', $path);

        // If empty after sanitization, reject
        if (empty($path)) {
            return null;
        }

        return $path;
    }

    /**
     * Format bytes into human readable format
     */
    private function formatBytes(int $bytes): string
    {
        if ($bytes >= 1073741824) { // 1 GB
            return round($bytes / 1073741824, 2) . ' GB';
        } elseif ($bytes >= 1048576) { // 1 MB
            return round($bytes / 1048576, 2) . ' MB';
        } elseif ($bytes >= 1024) { // 1 KB
            return round($bytes / 1024, 2) . ' KB';
        }
        return $bytes . ' bytes';
    }
}

