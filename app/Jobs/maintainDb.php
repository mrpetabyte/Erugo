<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use App\Models\User;
use App\Models\Share;
use App\Models\UploadSession;
use App\Models\ChunkUpload;
use App\Models\ReverseShareInvite;
use Illuminate\Support\Facades\Log;

class maintainDb implements ShouldQueue
{
    use Queueable;

    /**
     * Create a new job instance.
     */
    public function __construct() {}

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        Log::info('Starting maintainDb job');

        //delete any chunks over 7 days old, these have probably been left by failed or aborted uploads
        Log::info('Deleting chunks over 7 days old: ' . ChunkUpload::where('created_at', '<', now()->subDays(7))->count() . ' chunks');
        ChunkUpload::where('created_at', '<', now()->subDays(7))->delete();

        //delete any upload sessions over 7 days old, these have probably been left by failed or aborted uploads
        Log::info('Deleting upload sessions over 7 days old: ' . UploadSession::where('created_at', '<', now()->subDays(7))->count() . ' sessions');
        UploadSession::where('created_at', '<', now()->subDays(7))->delete();

        //and their files. Files are moved out of storage/app/uploads (and
        //unpacked bundles out of storage/app/bundles) when a share is made,
        //so anything still there after 7 days was abandoned. Without this, a
        //user could keep uploading and never make a share.
        $olderThan = now()->subDays(7)->getTimestamp();
        $this->deleteAbandonedUploads(storage_path('app/uploads'), $olderThan);
        $this->deleteAbandonedUploads(storage_path('app/bundles'), $olderThan);

        $this->cleanupGuestUsers();
    }

    /**
     * Clean up guest accounts by their lifecycle rather than by age.
     *
     * Guests are only ever created by a link invite (ReverseSharesController),
     * so their natural end-of-life is the invite, not an arbitrary age. Two cases:
     *
     * 1. Expired, unused link invites whose guest never uploaded: no share is
     *    tied to the invite, so both the invite and its guest can go. Delete the
     *    invite first (satisfying the guest_user_id FK), then the guest.
     * 2. Orphaned guests: guest accounts that no invite references and that own
     *    no shares. These are leftovers (e.g. from invites that were revoked or
     *    uploads that were cleaned up) and are safe to remove once inactive.
     */
    private function cleanupGuestUsers(): void
    {
        // 1. Expired, unused link invites -> delete invite, then its guest
        $expiredInvites = ReverseShareInvite::whereNotNull('guest_user_id')
            ->whereNull('completed_at')
            ->whereNotNull('expires_at')
            ->where('expires_at', '<', now())
            ->get();

        Log::info('Cleaning up expired unused invites: ' . $expiredInvites->count() . ' invites');
        foreach ($expiredInvites as $invite) {
            // A guest-flow share is ownerless (user_id null) and tied to the invite
            // via invite_id. It is NOT deleted at expiry - its files and row persist
            // until deletes_at (expires_at + clean_files_after_days), and only then
            // does cleanFiles() remove the invite (Share::cleanFiles). So if this
            // invite still has a live share, keep the invite (and guest) alive so
            // checkShareAccess can still resolve the requester through it.
            $hasLiveShare = Share::where('invite_id', $invite->id)
                ->where('status', '!=', 'deleted')
                ->exists();

            if ($hasLiveShare) {
                continue;
            }

            $guestId = $invite->guest_user_id;
            $invite->delete();

            $guest = User::find($guestId);
            if ($guest && $guest->is_guest && !$guest->shares()->exists()) {
                $guest->delete();
            }
        }

        // 2. Orphaned guests: no invite references them and they own no shares
        $orphanedGuests = User::where('is_guest', true)
            ->where('created_at', '<', now()->subDays(7))
            ->whereDoesntHave('invite')
            ->whereDoesntHave('shares')
            ->get();

        Log::info('Deleting orphaned guest users: ' . $orphanedGuests->count() . ' users');
        foreach ($orphanedGuests as $guest) {
            $guest->delete();
        }
    }

    private function deleteAbandonedUploads(string $dir, int $olderThan): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $deleted = 0;
        foreach (new \DirectoryIterator($dir) as $entry) {
            // Skip dotfiles such as .gitignore.
            if ($entry->isDot() || str_starts_with($entry->getFilename(), '.') || $entry->getMTime() >= $olderThan) {
                continue;
            }

            $path = $entry->getPathname();
            if ($entry->isDir() && !$entry->isLink()) {
                \Illuminate\Support\Facades\File::deleteDirectory($path);
            } else {
                @unlink($path);
            }
            $deleted++;
        }

        Log::info('Deleted abandoned uploads over 7 days old from ' . basename($dir) . ': ' . $deleted);
    }
}
