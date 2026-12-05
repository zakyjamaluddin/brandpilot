<?php

namespace App\Jobs;

use App\Models\ContentPost;
use App\Models\SocialIntegration;
use App\Notifications\ContentPublishedPushNotification;
use App\Notifications\YouTubeThumbnailNoticePushNotification;
use App\Services\ComposioService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class PublishContentJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(public ContentPost $post) {}

    public function handle(ComposioService $composio): void
    {
        // Kunci idempoten: hanya satu job yang boleh memproses post ini.
        // Mencegah duplikasi saat poll TikTok dan scheduler memicu di detik yang sama.
        $claimed = ContentPost::whereKey($this->post->id)
            ->where('status', 'pending')
            ->update(['status' => 'processing']);

        if (! $claimed) {
            Log::warning("Publish dilewati: ContentPost #{$this->post->id} sudah diproses job lain.");

            return;
        }

        $this->post->refresh();
        $team = $this->post->team;
        $finalCaption = $this->post->ai_generated_caption ?: $this->post->original_caption;

        // Segarkan status koneksi Composio dulu (akun EXPIRED tidak boleh dipakai)
        $composio->syncConnectedAccounts($team);

        // Ambil akun-akun yang terhubung
        $integrations = $team->hasMany(SocialIntegration::class)
            ->where('is_connected', true)
            ->get();

        if ($integrations->isEmpty()) {
            Log::warning("Tidak ada sosmed yang terhubung untuk memposting Tenant [{$team->name}]");
            $this->post->update(['status' => 'failed']);

            return;
        }

        $publishedPlatforms = [];
        $youtubeThumbnailFailed = false;
        // Ambil ID sosmed yang mungkin sudah tersimpan sebelumnya
        $platformPostIds = (array) ($this->post->platform_post_ids ?? []);

        // app/Jobs/PublishContentJob.php

        $postTitle = $this->post->title ?: Str::limit($this->post->original_caption, 70);
        $finalDescription = $this->post->ai_generated_caption ?: $this->post->original_caption;
        $isCarousel = ($this->post->media_type === 'carousel');
        $gallery = (array) ($this->post->media_gallery ?? []);

        // Pastikan URL video dapat diakses (fallback ke berkas lokal jika URL eksternal kedaluwarsa)
        $effectiveVideoUrl = $this->post->video_url;
        if (! empty($effectiveVideoUrl) && ! $isCarousel && ! str_contains($effectiveVideoUrl, '/storage/')) {
            try {
                $headCheck = Http::timeout(3)->head($effectiveVideoUrl);
                if (! $headCheck->successful()) {
                    $latestLocal = collect(Storage::disk('public')->files('videos'))
                        ->filter(fn ($f) => str_ends_with(strtolower($f), '.mp4'))
                        ->sortByDesc(fn ($f) => Storage::disk('public')->lastModified($f))
                        ->first();

                    if ($latestLocal && Storage::disk('public')->exists($latestLocal)) {
                        $effectiveVideoUrl = asset('storage/'.$latestLocal);
                        Log::info("Publish: URL video eksternal kedaluwarsa, fallback ke storage lokal: {$effectiveVideoUrl}");
                    }
                }
            } catch (\Throwable) {
                // Abaikan jika timeout head, biarkan URL asli dicoba
            }
        }

        foreach ($integrations as $integration) {
            // Jangan pernah memposting ulang platform yang sudah berhasil
            if (! empty($platformPostIds[$integration->platform])) {
                Log::info("Lewati {$integration->platform}: sudah terbit sebelumnya (".$platformPostIds[$integration->platform].').');

                continue;
            }

            try {
                $connId = $integration->composio_connection_id;

                // ==========================================
                // 1. FACEBOOK: NATIVE VIDEO vs MULTI-PHOTO ALBUM
                // ==========================================
                if ($integration->platform === 'facebook') {
                    $pageId = $integration->metadata['page_id'] ?? null;

                    // Validasi: page_id wajib ada di daftar halaman koneksi ini.
                    // Mencegah posting lintas tenant bila koneksi menunjuk page brand lain.
                    $availablePages = $composio->facebookPages($team, $connId);
                    $availableIds = array_column($availablePages, 'id');

                    if ($pageId && ! in_array((string) $pageId, $availableIds, true)) {
                        Log::error('Facebook: page_id '.$pageId.' tidak lagi dapat diakses koneksi '.$connId.'. Publikasi dibatalkan agar tidak salah halaman.', [
                            'available_pages' => $availablePages,
                        ]);

                        continue;
                    }

                    if (! $pageId) {
                        // Pilih halaman pertama yang belum dipakai tenant lain (cegah lintas brand)
                        $usedByOthers = SocialIntegration::where('platform', 'facebook')
                            ->where('team_id', '!=', $team->id)
                            ->get()
                            ->map(fn ($i) => (string) ($i->metadata['page_id'] ?? ''))
                            ->filter()
                            ->all();

                        foreach ($availablePages as $candidate) {
                            if (! in_array($candidate['id'], $usedByOthers, true)) {
                                $pageId = $candidate['id'];
                                $meta = (array) ($integration->metadata ?? []);
                                $meta['page_id'] = $pageId;
                                $meta['page_name'] = $candidate['name'];
                                $integration->update(['metadata' => $meta]);
                                Log::info('Facebook: page_id ditetapkan otomatis ke '.$pageId.' ('.$candidate['name'].').');
                                break;
                            }
                        }

                        if (! $pageId) {
                            Log::error('Facebook: semua halaman pada koneksi '.$connId.' sudah dipakai tenant lain. Hubungkan halaman khusus untuk tenant ini.');

                            continue;
                        }
                    }

                    if (! $pageId) {
                        Log::error('Facebook: page_id tidak ditemukan untuk koneksi '.$connId.'. Halaman FB belum diberikan izin MANAGE/CREATE_CONTENT.');

                        continue;
                    }

                    if ($isCarousel && count($gallery) > 1) {
                        // UNGGAH SEMUA FOTO SEBAGAI MULTI-PHOTO POST DI FACEBOOK
                        Log::info('Facebook: Memulai publikasi multi-photo ('.count($gallery).' foto)...');
                        $res = $composio->postFacebookCarouselAlbum(
                            $team,
                            $gallery, // Berisi URL publik Zaky Apps
                            $postTitle,
                            $finalDescription,
                            $pageId,
                            $connId
                        );
                    } elseif ($isCarousel && count($gallery) === 1) {
                        // Single Photo Post
                        $res = $composio->executeAction($team, 'FACEBOOK_CREATE_PHOTO_POST', [
                            'page_id' => (string) $pageId,
                            'url' => $gallery[0],
                            'message' => "{$postTitle}\n\n{$finalDescription}",
                            'published' => true,
                        ], $connId);
                    } else {
                        // Native Video Post
                        $res = $composio->executeAction($team, 'FACEBOOK_CREATE_VIDEO_POST', [
                            'page_id' => (string) $pageId,
                            'file_url' => $effectiveVideoUrl,
                            'title' => $postTitle,
                            'description' => $finalDescription,
                            'published' => true,
                        ], $connId);
                    }

                    if ($res['success']) {
                        $platformPostIds['facebook'] = (string) ($res['data']['data']['id'] ?? ($res['data']['id'] ?? 'fb_success'));
                        $publishedPlatforms['facebook'] = $platformPostIds['facebook'];
                        $this->post->update([
                            'status' => 'published',
                            'published_at' => now(),
                            'platform_post_ids' => $platformPostIds,
                        ]);
                        Log::info('✓ Facebook terbit dengan sukses!');

                        // Pasang custom thumbnail ke video Facebook jika tersedia
                        if (! $isCarousel && ! empty($this->post->thumbnail_url) && $platformPostIds['facebook'] !== 'fb_success') {
                            $composio->setFacebookVideoThumbnail(
                                $team,
                                (string) $pageId,
                                $platformPostIds['facebook'],
                                $this->post->thumbnail_url,
                                $connId
                            );
                        }
                    }
                }

                // ==========================================
                // 2. INSTAGRAM: REELS vs CAROUSEL (3-STEP)
                // ==========================================
                elseif ($integration->platform === 'instagram') {
                    if ($isCarousel && count($gallery) >= 2) {
                        // UNGGAH SEMUA FOTO SEBAGAI CAROUSEL DI INSTAGRAM
                        Log::info('Instagram: Memulai alur 3-langkah Instagram Carousel ('.count($gallery).' foto)...');
                        $res = $composio->postInstagramCarousel(
                            $team,
                            $gallery, // Berisi URL publik Zaky Apps
                            $finalDescription,
                            $connId
                        );
                    } else {
                        // Native Reel Video Post
                        $res = $composio->postInstagramReel(
                            $team,
                            $effectiveVideoUrl,
                            $finalDescription,
                            $connId,
                            $this->post->thumbnail_url
                        );
                    }

                    if ($res['success']) {
                        $platformPostIds['instagram'] = (string) ($res['data']['data']['id'] ?? ($res['data']['id'] ?? 'ig_success'));
                        $publishedPlatforms['instagram'] = $platformPostIds['instagram'];
                        $this->post->update([
                            'status' => 'published',
                            'published_at' => now(),
                            'platform_post_ids' => $platformPostIds,
                        ]);
                        Log::info('✓ Instagram terbit dengan sukses!');
                    }
                }

                // ==========================================
                // 3. YOUTUBE SHORTS UPLOAD
                // ==========================================
                elseif ($integration->platform === 'youtube') {
                    if ($isCarousel) {
                        Log::info('YouTube: Dilewati untuk konten Carousel (YouTube Shorts hanya mendukung video).');

                        continue;
                    }

                    Log::info('YouTube: Mempersiapkan upload video Shorts...');

                    // Ekstrak tag otomatis dari caption atau gunakan default
                    preg_match_all('/#(\w+)/', $finalCaption, $matches);
                    $tags = ! empty($matches[1]) ? array_slice($matches[1], 0, 8) : ['Shorts', 'Viral', 'BrandPilot'];

                    // Auth dari Composio, byte video dikirim langsung ke YouTube (resumable upload)
                    $res = $composio->uploadYoutubeVideo($team, $effectiveVideoUrl, [
                        'title' => substr($postTitle, 0, 95),
                        'description' => $finalDescription,
                        'tags' => $tags,
                        'categoryId' => '22', // People & Blogs
                        'privacyStatus' => 'public',
                        'mimetype' => 'video/mp4',
                    ], $connId);

                    if ($res['success']) {
                        $publishedPlatforms['youtube'] = (string) $res['video_id'];
                        $platformPostIds['youtube'] = (string) $res['video_id'];
                        $this->post->update([
                            'status' => 'published',
                            'published_at' => now(),
                            'platform_post_ids' => $platformPostIds,
                        ]);

                        // Upaya memasang custom thumbnail ke YouTube
                        if (! empty($this->post->thumbnail_url)) {
                            Log::info("YouTube: Mengunggah custom thumbnail ke video ID {$res['video_id']}...");
                            $thumbRes = $composio->updateYoutubeThumbnail(
                                $team,
                                (string) $res['video_id'],
                                $this->post->thumbnail_url,
                                $connId
                            );

                            if (! ($thumbRes['success'] ?? false)) {
                                $youtubeThumbnailFailed = true;
                                Log::warning('YouTube: Pemasangan thumbnail belum berhasil (video tetap tayang normal): '.($thumbRes['error'] ?? 'Unknown error'));
                            } else {
                                Log::info("✓ YouTube: Custom thumbnail berhasil dipasang ke video ID {$res['video_id']}!");
                            }
                        }

                        // Pastikan YouTube tidak membuang videonya (transcode gagal)
                        dispatch(function () use ($composio, $team, $res, $connId) {
                            sleep(15);
                            $status = $composio->youtubeProcessingStatus($team, $res['video_id'], $connId);
                            Log::info("YouTube: status pemrosesan {$res['video_id']} = ".($status ?? 'HILANG'));
                        })->delay(now()->addSeconds(15));

                    } else {
                        $isQuotaError = false;
                        $errCode = $res['error_code'] ?? null;
                        $errReason = strtolower((string) ($res['error_reason'] ?? ''));
                        $errMsg = strtolower((string) ($res['error'] ?? ''));

                        if ($errCode === 429 || $errReason === 'resource_exhausted' || $errReason === 'ratelimitexceeded') {
                            $isQuotaError = true;
                        } elseif ($errCode === 403 && (str_contains($errMsg, 'quota') || str_contains($errMsg, 'uploadlimitexceeded') || str_contains($errReason, 'quota'))) {
                            $isQuotaError = true;
                        } elseif (str_contains($errMsg, 'quota exceeded') || str_contains($errMsg, 'resource_exhausted') || str_contains($errMsg, 'upload limit exceeded')) {
                            $isQuotaError = true;
                        }

                        if ($isQuotaError) {
                            Log::warning('YouTube Quota Harian Habis (Reset jam 15.00 WIB). Postingan dijadwalkan ulang.', [
                                'error' => $res['error'] ?? null,
                            ]);

                            // Jadwalkan ulang postingan ke jam reset kuota berikutnya (jam 15:05 WIB)
                            $nextReset = now()->setTime(15, 5);
                            if (now()->isAfter($nextReset)) {
                                $nextReset->addDay();
                            }

                            $this->post->update([
                                'status' => 'pending',
                                'scheduled_at' => $nextReset,
                            ]);

                            return;
                        }

                        Log::error('YouTube: upload gagal', ['error' => $res['error'] ?? 'unknown']);
                    }
                }

            } catch (\Throwable $e) {
                Log::error("Gagal publish ke {$integration->platform}: ".$e->getMessage());
            }
        }
        // Status akhir: 'published' hanya jika ada platform yang benar-benar terbit
        if (! empty($publishedPlatforms)) {
            $this->post->update(['status' => 'published', 'published_at' => now()]);
        } elseif (empty($platformPostIds)) {
            $this->post->update(['status' => 'failed']);
        } else {
            // Semua platform sudah terbit pada proses sebelumnya
            $this->post->update(['status' => 'published']);
        }

        if (! empty($publishedPlatforms)) {
            // Push hanya saat ada publikasi baru — jangan kirim "sukses" palsu
            foreach ($team->members as $member) {
                $member->notify(new ContentPublishedPushNotification($this->post));
            }
        }

        // Jika upload video YouTube berhasil namun pemasangan thumbnail belum berhasil, kirim pemberitahuan edukatif ramah
        if ($youtubeThumbnailFailed) {
            foreach ($team->members as $member) {
                $member->notify(new YouTubeThumbnailNoticePushNotification($this->post));
            }
        }

        $this->deleteLocalVideoIfAllPlatformsPublished($integrations, $platformPostIds, $effectiveVideoUrl);

        Log::info("Publish selesai untuk ContentPost #{$this->post->id}. Berhasil ke: ".implode(', ', $publishedPlatforms));
    }

    /**
     * Hapus file video lokal di storage publik jika seluruh platform sosmed yang terintegrasi berhasil terbit.
     *
     * @param  Collection<int, SocialIntegration>  $integrations
     * @param  array<string, mixed>  $platformPostIds
     */
    protected function deleteLocalVideoIfAllPlatformsPublished($integrations, array $platformPostIds, ?string $effectiveVideoUrl): void
    {
        if ($this->post->media_type === 'carousel' || $integrations->isEmpty()) {
            return;
        }

        $allPublished = $integrations->every(
            fn (SocialIntegration $integration): bool => ! empty($platformPostIds[$integration->platform])
        );

        if (! $allPublished) {
            return;
        }

        $candidateUrls = array_unique(array_filter([
            $this->post->video_url,
            $effectiveVideoUrl,
        ]));

        foreach ($candidateUrls as $url) {
            $path = parse_url($url, PHP_URL_PATH) ?: $url;

            if (! str_contains($path, '/storage/videos/') && ! str_starts_with($path, 'videos/')) {
                continue;
            }

            $relativePath = 'videos/'.basename($path);

            try {
                if (Storage::disk('public')->exists($relativePath)) {
                    Storage::disk('public')->delete($relativePath);
                    Log::info("Auto-delete: File video lokal dihapus setelah berhasil terbit ke semua platform: {$relativePath}");
                }
            } catch (\Throwable $e) {
                Log::warning("Auto-delete: Gagal menghapus file video lokal {$relativePath}: {$e->getMessage()}");
            }
        }
    }
}
