<?php

namespace Tests\Feature;

use App\Services\Broadcaster;
use Tests\TestCase;

class BroadcastSizeTest extends TestCase
{
    public function test_small_updates_go_out_unchanged(): void
    {
        $data = ['id' => 1, 'status' => 'pending', 'details' => 'short'];

        $this->assertSame($data, app(Broadcaster::class)->fit($data));
    }

    public function test_updates_over_the_websocket_limit_are_shortened_and_marked(): void
    {
        config(['ghost.broadcast_max_bytes' => 8000]);
        $data = ['id' => 10, 'work_request_id' => 12, 'status' => 'pending', 'kind' => 'architecture', 'title' => 'Approve the architecture',
            'details' => str_repeat('Architecture doc line. ', 800), 'payload' => ['doc' => str_repeat('x', 9000)]];

        $fit = app(Broadcaster::class)->fit($data);

        $this->assertLessThanOrEqual(8000, strlen(json_encode($fit)));
        $this->assertTrue($fit['_truncated']);
        $this->assertSame([10, 12, 'pending', 'architecture', 'Approve the architecture'], [$fit['id'], $fit['work_request_id'], $fit['status'], $fit['kind'], $fit['title']]);
    }

    public function test_many_long_fields_fall_back_to_the_plain_top_level_values(): void
    {
        config(['ghost.broadcast_max_bytes' => 300]);
        $data = ['id' => 5, 'status' => 'running', 'runs' => array_fill(0, 50, ['output' => str_repeat('y', 500)])];

        $fit = app(Broadcaster::class)->fit($data);

        $this->assertSame(['id' => 5, 'status' => 'running', '_truncated' => true], $fit);
    }
}
