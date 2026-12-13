<?php

declare(strict_types=1);

/**
 * Twins of the reference's relay call fixtures
 * (sdk/rust/test_app/src/relay_call.rs), under the same factory ids,
 * tasklet names, channel names and payloads: relays that call another
 * relay from their graph and read the outcome as a `Flezha\Response`.
 *
 * - `call_pricing`: a flow callee answering `price:<input>` on its output
 *   `quotes`; an input starting `silent` is never answered.
 * - `call_orders`: a flow caller calling the instance `pricing`, answered from
 *   `quotes`.
 * - `call_agent`: a durable per-input keep-progress session answering
 *   `answer:<turn>`; `boom` fails the turn, `slow` answers after 2 s.
 * - `call_gateway`: an effectively-once caller calling `call_agent` by the
 *   session key of each `<session>:<text>` turn, and without creating it for a
 *   `resume:<session>:<text>` turn, both Response channels wired back into
 *   its calling tasklet.
 * - `call_tool_session`: a durable per-input session calling `pricing` from a
 *   turn and reading the outcome as its next turn.
 * - `call_orders_steps`: `call_orders` as a durable per-input session, so
 *   `order_ask`'s channel ends only in the call.
 * - `call_router`: routes each `<relay>:<text>` turn to that relay's `in`,
 *   which only a `call_pricing` relay may be; each outcome line ends with the
 *   tools `$ctx->callable()` reads.
 *
 * Every outcome is written to an output as one line,
 * `<request>=ok:<answer>@<target>/<created>` or
 * `<request>=error:<code>@<target>/<created>`.
 */

namespace Flezha\TestApp;

use Flezha\Attribute\Relay;
use Flezha\ChannelBuilder;
use Flezha\ChannelCodec;
use Flezha\Ctx;
use Flezha\Exception\NonRetryableException;
use Flezha\Response;
use Flezha\Routed;
use Flezha\Tasklet;

final class RelayCall
{
    public const DEADLINE_MS = 30_000;

    /**
     * The prefix a caller's tasklet puts on an outcome line, which no request
     * carries, so one output channel can feed both the call and the output.
     */
    public const OUTCOME = 'response ';

    /**
     * The prefix of a turn resuming a session that must already run: its call
     * may not create the callee.
     */
    public const RESUME = 'resume:';

    public static function render(Response $response): string
    {
        $outcome = $response->ok() ? "ok:{$response->value}" : "error:{$response->error?->getCode()}";
        $created = $response->created ? 'true' : 'false';

        return "{$response->request}={$outcome}@{$response->target}/{$created}";
    }

    /** What a caller's tasklet emits: a turn as it came, an outcome as its line. */
    public static function pass(mixed $input): string
    {
        return $input instanceof Response ? self::OUTCOME . self::render($input) : (string) $input;
    }

    public static function isOutcome(mixed $line): bool
    {
        return str_starts_with((string) $line, self::OUTCOME);
    }

    public static function isResume(mixed $line): bool
    {
        return str_starts_with((string) $line, self::RESUME);
    }

    public static function isTurn(mixed $line): bool
    {
        return !self::isOutcome($line) && !self::isResume($line);
    }

    public static function unprefixed(mixed $line): string
    {
        return substr((string) $line, strlen(self::OUTCOME));
    }

    /** The session a turn or an outcome line belongs to: what precedes its `:`. */
    public static function session(mixed $line): string
    {
        $line = (string) $line;
        $line = self::isOutcome($line) ? self::unprefixed($line) : $line;

        return explode(':', $line, 2)[0];
    }
}

#[Tasklet\Spec(name: 'pricing_quote')]
final class PricingQuote extends Tasklet
{
    public function run(mixed $input, Ctx $ctx): void
    {
        if (!str_starts_with($input, 'silent')) {
            $ctx->emit("price:$input");
        }
    }
}

#[Relay(factoryId: 'call_pricing')]
final class CallPricing extends \Flezha\Relay
{
    public static function channels(ChannelBuilder $c): void
    {
        $c->input('in', codec: ChannelCodec::Text, description: 'Prices a request')
            ->into(PricingQuote::class)
            ->output('quotes');
    }
}

#[Tasklet\Spec(name: 'router_ask')]
final class RouterAsk extends Tasklet
{
    public function run(mixed $input, Ctx $ctx): void
    {
        $ctx->emit(new Routed(RelayCall::session($input), 'in', $input));
    }
}

#[Tasklet\Spec(name: 'router_answer')]
final class RouterAnswer extends Tasklet
{
    public function run(mixed $input, Ctx $ctx): void
    {
        $line = new Response($input->request->value, $input->value, $input->error, $input->target, $input->created);
        $tools = implode(',', array_column($ctx->callable(), 'name'));
        $ctx->emit(RelayCall::render($line) . " tools={$tools}");
    }
}

#[Relay(factoryId: 'call_router')]
final class CallRouter extends \Flezha\Relay
{
    public static function channels(ChannelBuilder $c): void
    {
        $c->input('in', codec: ChannelCodec::Text)
            ->into(RouterAsk::class)
            ->named('route')
            ->call(deadlineMs: RelayCall::DEADLINE_MS, codec: ChannelCodec::Text, only: ['call_pricing'])
            ->into(RouterAnswer::class)
            ->output('routed');
    }
}

#[Tasklet\Spec(name: 'order_ask')]
final class OrderAsk extends PassThrough
{
}

#[Tasklet\Spec(name: 'order_priced')]
final class OrderPriced extends Tasklet
{
    public function run(mixed $input, Ctx $ctx): void
    {
        $ctx->emit(RelayCall::render($input));
    }
}

#[Relay(factoryId: 'call_orders')]
final class CallOrders extends \Flezha\Relay
{
    public static function channels(ChannelBuilder $c): void
    {
        $c->input('in', codec: ChannelCodec::Text)
            ->into(OrderAsk::class)
            ->named('order')
            ->call(
                'pricing',
                deadlineMs: RelayCall::DEADLINE_MS,
                answerChannel: 'quotes',
                codec: ChannelCodec::Text,
            )
            ->into(OrderPriced::class)
            ->output('priced');
    }
}

#[Relay(
    factoryId: 'call_orders_steps',
    run: ['steps' => ['each' => 'per_input']],
    durable: FIXTURE_DURABLE,
    maxDurationMs: 600_000,
)]
final class CallOrdersSteps extends \Flezha\Relay
{
    public static function channels(ChannelBuilder $c): void
    {
        CallOrders::channels($c);
    }
}

#[Tasklet\Spec(name: 'agent_turn')]
final class AgentTurn extends Tasklet
{
    public function run(mixed $input, Ctx $ctx): void
    {
        $text = str_contains($input, ':') ? explode(':', $input, 2)[1] : $input;
        if ($text === 'boom') {
            throw new NonRetryableException('the turn failed');
        }
        if ($text === 'slow') {
            sleep(2);
        }
        $ctx->emit("answer:$input");
    }
}

#[Relay(
    factoryId: 'call_agent',
    run: ['steps' => ['each' => 'per_input', 'on_failure' => 'keep_progress']],
    durable: FIXTURE_DURABLE,
    maxDurationMs: 600_000,
)]
final class CallAgent extends \Flezha\Relay
{
    public static function channels(ChannelBuilder $c): void
    {
        $c->input('turn', codec: ChannelCodec::Text)->into(AgentTurn::class)->output();
    }
}

#[Tasklet\Spec(name: 'gateway_account')]
final class GatewayAccount extends Tasklet
{
    public function run(mixed $input, Ctx $ctx): void
    {
        $ctx->emit(RelayCall::pass($input));
    }
}

#[Tasklet\Spec(name: 'gateway_resume')]
final class GatewayResume extends Tasklet
{
    public function run(mixed $input, Ctx $ctx): void
    {
        $ctx->emit(substr((string) $input, strlen(RelayCall::RESUME)));
    }
}

#[Tasklet\Spec(name: 'gateway_log')]
final class GatewayLog extends Tasklet
{
    public function run(mixed $input, Ctx $ctx): void
    {
        $ctx->emit(RelayCall::unprefixed($input));
    }
}

#[Relay(factoryId: 'call_gateway', run: ['flow' => ['exactly' => 'effectively_once']])]
final class CallGateway extends \Flezha\Relay
{
    public static function channels(ChannelBuilder $c): void
    {
        $account = $c->input('in', codec: ChannelCodec::Text)->into(GatewayAccount::class)->named('gateway');
        $account->filter(RelayCall::isTurn(...))
            ->keyBy(RelayCall::session(...))
            ->call(factory: 'call_agent', deadlineMs: RelayCall::DEADLINE_MS, codec: ChannelCodec::Text)
            ->into(GatewayAccount::class);
        $account->filter(RelayCall::isResume(...))
            ->into(GatewayResume::class)
            ->named('resume')
            ->keyBy(RelayCall::session(...))
            ->call(
                factory: 'call_agent',
                deadlineMs: RelayCall::DEADLINE_MS,
                create: false,
                codec: ChannelCodec::Text,
            )
            ->into(GatewayAccount::class);
        $account->filter(RelayCall::isOutcome(...))
            ->keyBy(RelayCall::session(...))
            ->into(GatewayLog::class)
            ->keyed()
            ->output('gateway_out');
    }
}

#[Tasklet\Spec(name: 'tool_turn')]
final class ToolTurn extends Tasklet
{
    public function run(mixed $input, Ctx $ctx): void
    {
        $ctx->emit(RelayCall::pass($input));
    }
}

#[Tasklet\Spec(name: 'tool_log')]
final class ToolLog extends Tasklet
{
    public function run(mixed $input, Ctx $ctx): void
    {
        $ctx->emit(RelayCall::unprefixed($input));
    }
}

#[Relay(
    factoryId: 'call_tool_session',
    run: ['steps' => ['each' => 'per_input']],
    durable: FIXTURE_DURABLE,
    maxDurationMs: 600_000,
)]
final class CallToolSession extends \Flezha\Relay
{
    public static function channels(ChannelBuilder $c): void
    {
        $turn = $c->input('turn', codec: ChannelCodec::Text)->into(ToolTurn::class)->named('tool');
        $turn->filter(static fn (mixed $line): bool => !RelayCall::isOutcome($line))
            ->call('pricing', deadlineMs: RelayCall::DEADLINE_MS, codec: ChannelCodec::Text)
            ->into(ToolTurn::class);
        $turn->filter(RelayCall::isOutcome(...))->into(ToolLog::class)->output('tool_out');
    }
}

final class OrderPlaced
{
    public function __construct(public string $pair, public float $amount, public string $status)
    {
    }
}

final class OrderToPlace
{
    public function __construct(public string $pair, public float $amount)
    {
    }
}

#[Tasklet\Spec(name: 'orders_place', inputType: OrderToPlace::class, outputType: OrderPlaced::class)]
final class OrdersPlace extends Tasklet
{
    public function run(mixed $input, Ctx $ctx): void
    {
        $ctx->emit(['pair' => $input['pair'], 'amount' => $input['amount'], 'status' => 'placed']);
    }
}

#[Tasklet\Spec(name: 'orders_audit')]
final class OrdersAudit extends Tasklet
{
    public function run(mixed $input, Ctx $ctx): void
    {
    }
}

/**
 * The `relay_api` fixture: `place` reads a JSON order, is described, and
 * answers through `placed`; `audit` reads text and answers nothing.
 */
#[Relay(factoryId: 'orders')]
final class Orders extends \Flezha\Relay
{
    public static function channels(ChannelBuilder $c): void
    {
        $c->input('place', description: 'Places an order')->into(OrdersPlace::class)->output('placed');
        $c->input('audit', codec: ChannelCodec::Text)->into(OrdersAudit::class);
    }
}

final class CallFixtures
{
    /** @return list<class-string<\Flezha\Relay>> */
    public static function all(): array
    {
        return [
            CallPricing::class,
            CallOrders::class,
            CallAgent::class,
            CallGateway::class,
            CallToolSession::class,
            CallOrdersSteps::class,
            CallRouter::class,
        ];
    }

    /** @return list<class-string<\Flezha\Relay>> the `relay_api` fixtures */
    public static function api(): array
    {
        return [Orders::class];
    }
}
