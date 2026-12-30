<?php

namespace Tests\Feature;

use App\Models\Notification;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsDomainData;
use Tests\TestCase;

class NotificationTest extends TestCase
{
    use RefreshDatabase;
    use BuildsDomainData;

    private User $user;
    private User $otherUser;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-06-15 10:00:00'));

        $company = $this->makeCompany();
        $this->user = $this->makeAdmin(['organization_id' => $company->id]);
        $this->otherUser = $this->makeOps(['organization_id' => $company->id]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function makeNotification(User $user, array $attributes = []): Notification
    {
        return Notification::create(array_merge([
            'user_id' => $user->id,
            'type' => 'request.scheduled',
            'title' => 'Calibration visit scheduled',
            'body' => 'Your calibration request has been scheduled.',
            'data' => ['request_id' => 1, 'request_number' => 'CR-2026-00001'],
        ], $attributes));
    }

    public function test_notifications_are_scoped_to_the_authenticated_user(): void
    {
        $read = $this->makeNotification($this->user, [
            'type' => 'request.created',
            'title' => 'Already read',
            'read_at' => Carbon::parse('2026-06-15 09:00:00'),
        ]);
        $unreadA = $this->makeNotification($this->user);
        $unreadB = $this->makeNotification($this->user, [
            'type' => 'report.returned',
            'title' => 'Report returned for correction',
            'body' => 'Please correct the report.',
            'data' => null,
        ]);
        $otherNotification = $this->makeNotification($this->otherUser, [
            'title' => 'Other user notification',
        ]);

        Sanctum::actingAs($this->user);

        $response = $this->getJson('/api/v1/notifications');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Notifications retrieved.')
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('meta.per_page', 20)
            ->assertJsonPath('meta.last_page', 1)
            ->assertJsonPath('meta.from', 1)
            ->assertJsonPath('meta.to', 3)
            ->assertJsonPath('meta.unread_count', 2);

        // Newest first; another user's notification never appears.
        $this->assertSame(
            [$unreadB->id, $unreadA->id, $read->id],
            array_column($response->json('data'), 'id')
        );
        $this->assertNotContains($otherNotification->id, array_column($response->json('data'), 'id'));

        $response->assertJsonPath('data.0.id', $unreadB->id)
            ->assertJsonPath('data.0.type', 'report.returned')
            ->assertJsonPath('data.0.title', 'Report returned for correction')
            ->assertJsonPath('data.0.body', 'Please correct the report.')
            ->assertJsonPath('data.0.data', null)
            ->assertJsonPath('data.0.read_at', null)
            ->assertJsonPath('data.0.is_read', false)
            ->assertJsonPath('data.1.id', $unreadA->id)
            ->assertJsonPath('data.1.data.request_number', 'CR-2026-00001')
            ->assertJsonPath('data.1.is_read', false)
            ->assertJsonPath('data.2.id', $read->id)
            ->assertJsonPath('data.2.is_read', true);

        $this->assertSame('2026-06-15T09:00:00.000000Z', $response->json('data.2.read_at'));
        $this->assertSame('2026-06-15T10:00:00.000000Z', $response->json('data.0.created_at'));
        $this->assertSame('2026-06-15T10:00:00.000000Z', $response->json('data.0.updated_at'));

        // unread filter (accepts 1/0/true/false).
        $this->getJson('/api/v1/notifications?unread=1')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.unread_count', 2)
            ->assertJsonPath('data.0.id', $unreadB->id)
            ->assertJsonPath('data.1.id', $unreadA->id);

        $this->getJson('/api/v1/notifications?unread=true')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.total', 2);

        // unread=0 means "no filter", so read notifications are included again.
        $this->getJson('/api/v1/notifications?unread=0')
            ->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.unread_count', 2);

        // The other user sees only their own notification.
        Sanctum::actingAs($this->otherUser);

        $this->getJson('/api/v1/notifications')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('meta.unread_count', 1)
            ->assertJsonPath('data.0.id', $otherNotification->id);
    }

    public function test_notifications_support_pagination_with_per_page_clamping(): void
    {
        $first = $this->makeNotification($this->user);
        $second = $this->makeNotification($this->user);
        $third = $this->makeNotification($this->user);

        Sanctum::actingAs($this->user);

        $page1 = $this->getJson('/api/v1/notifications?per_page=2');
        $page1->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.per_page', 2)
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('meta.from', 1)
            ->assertJsonPath('meta.to', 2)
            ->assertJsonPath('meta.unread_count', 3);

        $this->assertSame([$third->id, $second->id], array_column($page1->json('data'), 'id'));

        $page2 = $this->getJson('/api/v1/notifications?per_page=2&page=2');
        $page2->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.current_page', 2)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('meta.from', 3)
            ->assertJsonPath('meta.to', 3);
        $this->assertSame([$first->id], array_column($page2->json('data'), 'id'));

        // per_page is clamped to at most 100, and non-positive/non-numeric values fall back to 20.
        $this->getJson('/api/v1/notifications?per_page=500')
            ->assertOk()
            ->assertJsonPath('meta.per_page', 100);

        $this->getJson('/api/v1/notifications?per_page=0')
            ->assertOk()
            ->assertJsonPath('meta.per_page', 20);

        $this->getJson('/api/v1/notifications?per_page=abc')
            ->assertOk()
            ->assertJsonPath('meta.per_page', 20);
    }

    public function test_mark_read_is_owner_only_idempotent_and_read_all_is_scoped_to_the_caller(): void
    {
        $read = $this->makeNotification($this->user, [
            'read_at' => Carbon::parse('2026-06-15 09:00:00'),
        ]);
        $unreadA = $this->makeNotification($this->user);
        $unreadB = $this->makeNotification($this->user);
        $otherNotification = $this->makeNotification($this->otherUser);

        Sanctum::actingAs($this->user);

        // Marking one notification as read stores the current timestamp.
        $mark = $this->postJson("/api/v1/notifications/{$unreadA->id}/read");

        $mark->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Notification marked as read.')
            ->assertJsonPath('data.id', $unreadA->id)
            ->assertJsonPath('data.is_read', true)
            ->assertJsonPath('data.read_at', '2026-06-15T10:00:00.000000Z');

        // Repeating the call later is a no-op: the original read_at is preserved.
        Carbon::setTestNow(Carbon::parse('2026-06-15 10:05:00'));

        $this->postJson("/api/v1/notifications/{$unreadA->id}/read")
            ->assertOk()
            ->assertJsonPath('data.is_read', true)
            ->assertJsonPath('data.read_at', '2026-06-15T10:00:00.000000Z');

        $this->assertSame('2026-06-15T10:00:00.000000Z', $unreadA->fresh()->read_at->toJSON());
        $this->assertNotNull($read->fresh()->read_at);

        // The other user's read-all only touches their own notifications.
        Sanctum::actingAs($this->otherUser);

        $this->postJson('/api/v1/notifications/read-all')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'All notifications marked as read.')
            ->assertJsonPath('data.updated', 1);

        $this->assertNotNull($otherNotification->fresh()->read_at);
        $this->assertNull($unreadB->fresh()->read_at);

        // Back to the first user: only unreadB remains unread.
        Sanctum::actingAs($this->user);

        $this->getJson('/api/v1/notifications?unread=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('meta.unread_count', 1)
            ->assertJsonPath('data.0.id', $unreadB->id);

        // A user cannot mark somebody else's notification as read, even via a valid id.
        $this->postJson("/api/v1/notifications/{$otherNotification->id}/read")
            ->assertStatus(403)
            ->assertJsonPath('success', false)
            ->assertJsonPath('error.code', 'FORBIDDEN');

        // Read-all now only updates unreadB; running it again updates nothing.
        $this->postJson('/api/v1/notifications/read-all')
            ->assertOk()
            ->assertJsonPath('data.updated', 1);

        $this->postJson('/api/v1/notifications/read-all')
            ->assertOk()
            ->assertJsonPath('data.updated', 0);

        $this->getJson('/api/v1/notifications')
            ->assertOk()
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.unread_count', 0);

        foreach ($this->user->notifications()->get() as $notification) {
            $this->assertNotNull($notification->read_at);
        }
    }

    public function test_notification_endpoints_validate_filters_and_require_authentication(): void
    {
        // Guest requests are rejected before anything else.
        $this->getJson('/api/v1/notifications')
            ->assertStatus(401)
            ->assertJsonPath('success', false)
            ->assertJsonPath('error.code', 'UNAUTHENTICATED');

        $notification = $this->makeNotification($this->user);

        Sanctum::actingAs($this->user);

        $this->getJson('/api/v1/notifications?unread=maybe')
            ->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('error.code', 'VALIDATION_ERROR')
            ->assertJsonStructure(['error' => ['code', 'details' => ['unread']]]);

        $this->getJson('/api/v1/notifications?unread=2')
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_ERROR');

        $this->postJson('/api/v1/notifications/999999/read')
            ->assertStatus(404)
            ->assertJsonPath('success', false)
            ->assertJsonPath('error.code', 'NOT_FOUND');

        // Sanity check: the existing notification is still retrievable.
        $this->getJson('/api/v1/notifications')
            ->assertOk()
            ->assertJsonPath('data.0.id', $notification->id);
    }
}
