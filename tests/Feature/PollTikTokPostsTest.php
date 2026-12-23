<?php

namespace Tests\Feature;

use App\Jobs\PublishContentJob;
use App\Models\ContentPost;
use App\Models\Team;
use App\Services\GeminiService;
use App\Services\TikTok\TikTokCheckerManager;
use App\Services\TikTok\ZakyAppsChecker;
use App\Services\ZakyTikTokDownloaderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class PollTikTokPostsTest extends TestCase
{
    use RefreshDatabase;

    public function test_zaky_apps_checker_fetches_count_8_and_returns_all_non_pinned_posts(): void
    {
        Http::fake([
            'https://tiktok-downloader.zakyapps.my.id/api/v1/user/latest' => Http::response([
                'ok' => true,
                'data' => [
                    'videos' => [
                        ['id' => 'pinned_1', 'title' => 'Pinned Video', 'is_pinned' => true],
                        ['id' => 'post_3', 'title' => 'Newest Video', 'is_pinned' => false],
                        ['id' => 'post_2', 'title' => 'Second Video', 'is_pinned' => false],
                        ['id' => 'post_1', 'title' => 'Third Video', 'is_pinned' => false],
                    ],
                ],
            ], 200),
        ]);

        $checker = new ZakyAppsChecker;
        $posts = $checker->getLatestNonPinnedPosts('https://www.tiktok.com/@brandpilot');

        Http::assertSent(function ($request): bool {
            return $request['count'] === 8
                && $request['username'] === 'brandpilot';
        });

        $this->assertCount(3, $posts);
        $this->assertSame(['post_3', 'post_2', 'post_1'], array_column($posts, 'post_id'));
    }

    public function test_poll_tiktok_publishes_all_new_posts_chronologically_since_last_synced_id(): void
    {
        Bus::fake([PublishContentJob::class]);

        $team = Team::create([
            'name' => 'Tenant Multi Post',
            'slug' => 'tenant-multi-post',
            'subscription_status' => 'active',
            'tiktok_profile_url' => 'https://www.tiktok.com/@brandpilot',
            'tiktok_ownership_confirmed' => true,
            'last_tiktok_post_id' => 'post_100',
        ]);

        $checker = Mockery::mock(TikTokCheckerManager::class);
        $checker->shouldReceive('getLatestNonPinnedPosts')
            ->once()
            ->with('https://www.tiktok.com/@brandpilot', Mockery::on(fn (Team $t): bool => $t->id === $team->id), 8)
            ->andReturn([
                [
                    'post_id' => 'post_103',
                    'caption' => 'Post 103 (Terbaru)',
                    'video_url' => 'https://www.tiktok.com/@brandpilot/video/post_103',
                    'direct_download_url' => null,
                    'cover_url' => null,
                    'is_carousel' => false,
                    'images' => [],
                    'posted_at' => now(),
                    'source' => 'zakyapps',
                ],
                [
                    'post_id' => 'post_102',
                    'caption' => 'Post 102',
                    'video_url' => 'https://www.tiktok.com/@brandpilot/video/post_102',
                    'direct_download_url' => null,
                    'cover_url' => null,
                    'is_carousel' => false,
                    'images' => [],
                    'posted_at' => now()->subMinutes(5),
                    'source' => 'zakyapps',
                ],
                [
                    'post_id' => 'post_101',
                    'caption' => 'Post 101 (Terlama dari batch baru)',
                    'video_url' => 'https://www.tiktok.com/@brandpilot/video/post_101',
                    'direct_download_url' => null,
                    'cover_url' => null,
                    'is_carousel' => false,
                    'images' => [],
                    'posted_at' => now()->subMinutes(10),
                    'source' => 'zakyapps',
                ],
                [
                    'post_id' => 'post_100',
                    'caption' => 'Sudah terbit sebelumnya',
                    'video_url' => 'https://www.tiktok.com/@brandpilot/video/post_100',
                    'direct_download_url' => null,
                    'cover_url' => null,
                    'is_carousel' => false,
                    'images' => [],
                    'posted_at' => now()->subHour(),
                    'source' => 'zakyapps',
                ],
            ]);

        $downloadedUrls = [];
        $downloader = Mockery::mock(ZakyTikTokDownloaderService::class);
        $downloader->shouldReceive('downloadMedia')
            ->times(3)
            ->andReturnUsing(function (string $url) use (&$downloadedUrls): array {
                $downloadedUrls[] = $url;

                return [
                    'type' => 'video',
                    'public_url' => 'https://example.test/storage/videos/test.mp4',
                    'local_path' => 'videos/test.mp4',
                    'title' => 'Downloaded',
                    'thumbnail_public_url' => null,
                ];
            });

        $gemini = Mockery::mock(GeminiService::class);

        $this->app->instance(TikTokCheckerManager::class, $checker);
        $this->app->instance(ZakyTikTokDownloaderService::class, $downloader);
        $this->app->instance(GeminiService::class, $gemini);

        $this->artisan('brandpilot:poll-tiktok')->assertSuccessful();

        // Diproses kronologis: post_101 -> post_102 -> post_103
        $this->assertSame([
            'https://www.tiktok.com/@brandpilot/video/post_101',
            'https://www.tiktok.com/@brandpilot/video/post_102',
            'https://www.tiktok.com/@brandpilot/video/post_103',
        ], $downloadedUrls);

        $createdIds = ContentPost::where('team_id', $team->id)
            ->orderBy('id')
            ->pluck('tiktok_post_id')
            ->all();

        $this->assertSame(['post_101', 'post_102', 'post_103'], $createdIds);
        $this->assertSame('post_103', $team->fresh()->last_tiktok_post_id);
        Bus::assertDispatchedTimes(PublishContentJob::class, 3);
    }

    public function test_poll_tiktok_only_publishes_one_latest_post_for_new_tenant_without_last_synced_id(): void
    {
        Bus::fake([PublishContentJob::class]);

        $team = Team::create([
            'name' => 'Tenant Baru',
            'slug' => 'tenant-baru',
            'subscription_status' => 'active',
            'tiktok_profile_url' => 'https://www.tiktok.com/@tenantbaru',
            'tiktok_ownership_confirmed' => true,
            'last_tiktok_post_id' => null,
        ]);

        $checker = Mockery::mock(TikTokCheckerManager::class);
        $checker->shouldReceive('getLatestNonPinnedPosts')
            ->once()
            ->andReturn([
                [
                    'post_id' => 'new_2',
                    'caption' => 'Video Paling Baru',
                    'video_url' => 'https://www.tiktok.com/@tenantbaru/video/new_2',
                    'direct_download_url' => null,
                    'cover_url' => null,
                    'is_carousel' => false,
                    'images' => [],
                    'posted_at' => now(),
                    'source' => 'zakyapps',
                ],
                [
                    'post_id' => 'new_1',
                    'caption' => 'Video Lama',
                    'video_url' => 'https://www.tiktok.com/@tenantbaru/video/new_1',
                    'direct_download_url' => null,
                    'cover_url' => null,
                    'is_carousel' => false,
                    'images' => [],
                    'posted_at' => now()->subDay(),
                    'source' => 'zakyapps',
                ],
            ]);

        $downloader = Mockery::mock(ZakyTikTokDownloaderService::class);
        $downloader->shouldReceive('downloadMedia')
            ->once()
            ->andReturn([
                'type' => 'video',
                'public_url' => 'https://example.test/storage/videos/new2.mp4',
                'local_path' => 'videos/new2.mp4',
                'title' => 'Downloaded',
                'thumbnail_public_url' => null,
            ]);

        $gemini = Mockery::mock(GeminiService::class);

        $this->app->instance(TikTokCheckerManager::class, $checker);
        $this->app->instance(ZakyTikTokDownloaderService::class, $downloader);
        $this->app->instance(GeminiService::class, $gemini);

        $this->artisan('brandpilot:poll-tiktok')->assertSuccessful();

        $createdIds = ContentPost::where('team_id', $team->id)
            ->pluck('tiktok_post_id')
            ->all();

        $this->assertSame(['new_2'], $createdIds);
        $this->assertSame('new_2', $team->fresh()->last_tiktok_post_id);
        Bus::assertDispatchedTimes(PublishContentJob::class, 1);
    }

    public function test_poll_tiktok_stops_batch_on_failure_so_failed_post_is_retried_next_cycle(): void
    {
        Bus::fake([PublishContentJob::class]);

        $team = Team::create([
            'name' => 'Tenant Partial Fail',
            'slug' => 'tenant-partial-fail',
            'subscription_status' => 'active',
            'tiktok_profile_url' => 'https://www.tiktok.com/@partialfail',
            'tiktok_ownership_confirmed' => true,
            'last_tiktok_post_id' => 'post_10',
        ]);

        $checker = Mockery::mock(TikTokCheckerManager::class);
        $checker->shouldReceive('getLatestNonPinnedPosts')
            ->once()
            ->andReturn([
                [
                    'post_id' => 'post_13',
                    'caption' => 'Post 13',
                    'video_url' => 'https://www.tiktok.com/@partialfail/video/post_13',
                    'direct_download_url' => null,
                    'cover_url' => null,
                    'is_carousel' => false,
                    'images' => [],
                    'posted_at' => now(),
                    'source' => 'zakyapps',
                ],
                [
                    'post_id' => 'post_12',
                    'caption' => 'Post 12 (Akan gagal)',
                    'video_url' => 'https://www.tiktok.com/@partialfail/video/post_12',
                    'direct_download_url' => null,
                    'cover_url' => null,
                    'is_carousel' => false,
                    'images' => [],
                    'posted_at' => now()->subMinutes(5),
                    'source' => 'zakyapps',
                ],
                [
                    'post_id' => 'post_11',
                    'caption' => 'Post 11 (Berhasil)',
                    'video_url' => 'https://www.tiktok.com/@partialfail/video/post_11',
                    'direct_download_url' => null,
                    'cover_url' => null,
                    'is_carousel' => false,
                    'images' => [],
                    'posted_at' => now()->subMinutes(10),
                    'source' => 'zakyapps',
                ],
                [
                    'post_id' => 'post_10',
                    'caption' => 'Post 10 (Sudah sync)',
                    'video_url' => 'https://www.tiktok.com/@partialfail/video/post_10',
                    'direct_download_url' => null,
                    'cover_url' => null,
                    'is_carousel' => false,
                    'images' => [],
                    'posted_at' => now()->subHour(),
                    'source' => 'zakyapps',
                ],
            ]);

        $downloader = Mockery::mock(ZakyTikTokDownloaderService::class);
        $downloader->shouldReceive('downloadMedia')
            ->once()
            ->with('https://www.tiktok.com/@partialfail/video/post_11', null, [], null)
            ->andReturn([
                'type' => 'video',
                'public_url' => 'https://example.test/storage/videos/post11.mp4',
                'local_path' => 'videos/post11.mp4',
                'title' => 'Downloaded 11',
                'thumbnail_public_url' => null,
            ]);
        $downloader->shouldReceive('downloadMedia')
            ->once()
            ->with('https://www.tiktok.com/@partialfail/video/post_12', null, [], null)
            ->andThrow(new RuntimeException('Temporary download error'));

        $gemini = Mockery::mock(GeminiService::class);

        $this->app->instance(TikTokCheckerManager::class, $checker);
        $this->app->instance(ZakyTikTokDownloaderService::class, $downloader);
        $this->app->instance(GeminiService::class, $gemini);

        $this->artisan('brandpilot:poll-tiktok')->assertSuccessful();

        $createdIds = ContentPost::where('team_id', $team->id)
            ->pluck('tiktok_post_id')
            ->all();

        $this->assertSame(['post_11'], $createdIds);
        $this->assertSame('post_11', $team->fresh()->last_tiktok_post_id);
        Bus::assertDispatchedTimes(PublishContentJob::class, 1);
    }
}
