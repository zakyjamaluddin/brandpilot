<?php

namespace Tests\Feature;

use App\Jobs\PublishContentJob;
use App\Models\ContentPost;
use App\Models\SocialIntegration;
use App\Models\Team;
use App\Services\ComposioService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

class PublishContentAutoDeleteTest extends TestCase
{
    use RefreshDatabase;

    public function test_local_video_is_deleted_when_all_integrated_platforms_succeed(): void
    {
        Storage::fake('public');
        Queue::fake();

        Storage::disk('public')->put('videos/test-video.mp4', 'fake-video-content');

        $team = Team::create([
            'name' => 'Test Team',
            'slug' => 'test-team',
            'subscription_status' => 'active',
        ]);

        SocialIntegration::create([
            'team_id' => $team->id,
            'platform' => 'facebook',
            'composio_connection_id' => 'conn_fb',
            'is_connected' => true,
            'metadata' => ['page_id' => 'page_1'],
        ]);

        SocialIntegration::create([
            'team_id' => $team->id,
            'platform' => 'youtube',
            'composio_connection_id' => 'conn_yt',
            'is_connected' => true,
        ]);

        $post = ContentPost::create([
            'team_id' => $team->id,
            'tiktok_post_id' => '1234567890',
            'title' => 'Test Video',
            'media_type' => 'video',
            'original_caption' => 'Test caption #Shorts',
            'video_url' => asset('storage/videos/test-video.mp4'),
            'status' => 'pending',
        ]);

        $composio = Mockery::mock(ComposioService::class);
        $composio->shouldReceive('syncConnectedAccounts')->once();
        $composio->shouldReceive('facebookPages')->once()->andReturn([
            ['id' => 'page_1', 'name' => 'Test Page'],
        ]);
        $composio->shouldReceive('executeAction')->once()->andReturn([
            'success' => true,
            'data' => ['id' => 'fb_post_123'],
        ]);
        $composio->shouldReceive('uploadYoutubeVideo')->once()->andReturn([
            'success' => true,
            'video_id' => 'yt_vid_123',
        ]);

        (new PublishContentJob($post))->handle($composio);

        Storage::disk('public')->assertMissing('videos/test-video.mp4');
        $this->assertSame('published', $post->fresh()->status);
    }

    public function test_local_video_is_kept_when_any_integrated_platform_fails(): void
    {
        Storage::fake('public');
        Queue::fake();

        Storage::disk('public')->put('videos/keep-video.mp4', 'fake-video-content');

        $team = Team::create([
            'name' => 'Test Team 2',
            'slug' => 'test-team-2',
            'subscription_status' => 'active',
        ]);

        SocialIntegration::create([
            'team_id' => $team->id,
            'platform' => 'facebook',
            'composio_connection_id' => 'conn_fb_2',
            'is_connected' => true,
            'metadata' => ['page_id' => 'page_2'],
        ]);

        SocialIntegration::create([
            'team_id' => $team->id,
            'platform' => 'youtube',
            'composio_connection_id' => 'conn_yt_2',
            'is_connected' => true,
        ]);

        $post = ContentPost::create([
            'team_id' => $team->id,
            'tiktok_post_id' => '9876543210',
            'title' => 'Test Keep Video',
            'media_type' => 'video',
            'original_caption' => 'Test caption #Shorts',
            'video_url' => asset('storage/videos/keep-video.mp4'),
            'status' => 'pending',
        ]);

        $composio = Mockery::mock(ComposioService::class);
        $composio->shouldReceive('syncConnectedAccounts')->once();
        $composio->shouldReceive('facebookPages')->once()->andReturn([
            ['id' => 'page_2', 'name' => 'Test Page 2'],
        ]);
        $composio->shouldReceive('executeAction')->once()->andReturn([
            'success' => true,
            'data' => ['id' => 'fb_post_456'],
        ]);
        $composio->shouldReceive('uploadYoutubeVideo')->once()->andReturn([
            'success' => false,
            'error' => 'Unauthorized',
        ]);

        (new PublishContentJob($post))->handle($composio);

        Storage::disk('public')->assertExists('videos/keep-video.mp4');
        $this->assertSame('published', $post->fresh()->status);
    }
}
