<?php

namespace Tests\Feature;

use App\Ai\Agents\GeneralistAgent;
use App\Jobs\ExecuteAgentTaskJob;
use App\Models\Project;
use App\Models\Task;
use App\Services\AgentCostEstimator;
use App\Services\WorkspaceManagerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\StreamableAgentResponse;
use Laravel\Ai\Streaming\Events\StreamEnd;
use Laravel\Ai\Streaming\Events\TextDelta;
use Tests\TestCase;

class AgentCostTest extends TestCase
{
    use RefreshDatabase;

    public function test_exact_model_rates_account_for_cache_and_reasoning_only_once(): void
    {
        config(['ai.model_pricing' => [
            'openai' => [
                'team/tiny.v1' => ['input' => 2, 'output' => 8, 'cache_read' => 0, 'cache_write' => 4],
                'incomplete' => ['input' => 0],
            ],
        ]]);
        $estimator = app(AgentCostEstimator::class);
        $usage = new TextUsage(1000000, 100000, 500000, 100000, 25000);

        // 400k uncached at 2, 500k free reads, 100k writes at 4 and 100k output at 8.
        $this->assertSame(2.0, $estimator->estimate('OpenAI', 'team/tiny.v1', $usage));
        $this->assertSame(3.5, $estimator->estimate('openai', 'team/tiny.v2', $usage));
        $this->assertSame(3.5, $estimator->estimate('openai', 'incomplete', $usage));
        $this->assertSame(4.5, $estimator->estimate('anthropic', 'team/tiny.v1', $usage));
        $this->assertSame(0.0, $estimator->estimate('openai', 'team/tiny.v1', new TextUsage));
    }

    public function test_inconsistent_cache_counts_do_not_make_an_estimate_negative(): void
    {
        config(['ai.model_pricing' => ['example' => ['tiny' => ['input' => 2, 'output' => 5, 'cache_read' => 0]]]]);
        $usage = new TextUsage(1000, 200, 2000);
        $this->assertSame(0.003, app(AgentCostEstimator::class)->estimate('example', 'tiny', $usage));
    }

    public function test_summary_usage_counts_towards_the_task_budget(): void
    {
        config(['ai.model_pricing' => ['openai' => ['tiny.v1' => ['input' => 2, 'output' => 8]]]]);
        $project = Project::create(['name' => 'Example', 'workspace_path' => '/workspaces/demo']);
        $workflow = $project->workflows()->create(['name' => 'Main']);
        $node = $workflow->agentNodes()->create([
            'name' => 'Writer',
            'role_title' => 'Writer',
            'agent_class' => GeneralistAgent::class,
            'provider' => 'openai',
            'model_name' => 'tiny.v1',
        ]);
        $task = Task::create([
            'project_id' => $project->id,
            'workflow_id' => $workflow->id,
            'assigned_node_id' => $node->id,
            'title' => 'Draft',
            'description' => 'Summarize',
            'budget_limit_usd' => 0.05,
        ]);

        Event::fake();
        $this->mock(WorkspaceManagerService::class)->shouldReceive('resolveTaskDirectory')->andReturn('.');
        $this->partialMock(GeneralistAgent::class)->shouldReceive('stream')->twice()->andReturn(
            new StreamableAgentResponse('primary', function () {
                yield new StreamEnd('a', 'stop', new TextUsage(10000, 0), 1);
            }, new Meta('openai', 'tiny.v1')),
            new StreamableAgentResponse('summary', function () {
                yield new TextDelta('b', 'message', 'Done', 2);
                yield new StreamEnd('c', 'stop', new TextUsage(5000, 2500, 2000, null, 500), 3);
            }, new Meta('openai', 'tiny.v1')),
        );

        (new ExecuteAgentTaskJob($task))->handle();

        $run = $task->runs()->sole();
        $this->assertSame(15000, $run->prompt_tokens);
        $this->assertSame(2500, $run->completion_tokens);
        $this->assertSame(500, $run->reasoning_tokens);
        $this->assertSame('0.0500', $run->cost_usd);
        $task->refresh();
        $this->assertSame(17500, $task->total_tokens);
        $this->assertSame('0.0500', $task->total_cost_usd);
        $this->assertSame('halted_budget', $task->status);
    }
}
