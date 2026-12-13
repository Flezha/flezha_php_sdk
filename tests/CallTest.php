<?php

declare(strict_types=1);

namespace Flezha\Tests;

use Flezha\Attribute\Relay;
use Flezha\ChannelBuilder;
use Flezha\ChannelCodec;
use Flezha\Ctx;
use Flezha\Exception\FlezhaException;
use Flezha\Ffi\Core;
use Flezha\Graph\HostClassDecl;
use Flezha\Graph\Validate;
use Flezha\Response;
use Flezha\Routed;
use Flezha\Tasklet;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * `call(...)`: a chain's end on another relay. The builder records the
 * `call` link and declares the Response channel `<channel>.response`; an emit
 * on the calling channel leaves as one plugin output per request, with the
 * call chain's transforms and key applied here; each outcome arrives as a
 * `Response` decoded from the controller's envelope. The refusals are the
 * core's, reached through this builder.
 */
final class CallTest extends RepositoryTestCase
{
    use Dispatches;

    public function testTheCallLinkClosesTheChainAndTheResponseChannelIsAnEntry(): void
    {
        $channels = HostClassDecl::of(CallingBack::spec())['channels'];

        self::assertSame([
            [['link' => 'named', 'name' => 'quote']],
            [['link' => 'call', 'target' => 'pricing', 'deadline_ms' => 500, 'create' => true,
                'response' => 'quote.response']],
        ], $channels[1]['chains']);
        self::assertSame(['quote.response', 'entry'], [$channels[2]['name'], $channels[2]['kind']]);
        self::assertSame([[['link' => 'into', 'tasklet' => 0]]], $channels[2]['chains']);
    }

    public function testAFactoryCallRecordsCreateChannelAndItsKey(): void
    {
        self::assertSame(
            [['link' => 'transform'], ['link' => 'transform'], ['link' => 'key'], ['link' => 'call', 'factory' => 'agent', 'deadline_ms' => 60_000,
                'create' => false, 'channel' => 'turn', 'answer_channel' => 'reply',
                'response' => 'call_ask.response']],
            HostClassDecl::of(CallingFactory::spec())['channels'][1]['chains'][0],
        );
    }

    public function testTheCoreDerivesTheCallEndAndItsResponseChannel(): void
    {
        $derived = array_map(
            static fn (array $c): array => [
                $c['name'], $c['kind'], $c['producer'], array_column($c['consumers'], 'tasklet'),
            ],
            self::derive(CallingBack::spec())['channels'],
        );

        self::assertSame(
            [['in', 'entry', null, [0]], ['quote', 'plugin', 0, []], ['quote.response', 'entry', null, [0]]],
            $derived,
        );
    }

    /** @return iterable<string, array{string, class-string<\Flezha\Relay>}> */
    public static function refusals(): iterable
    {
        yield 'beside a sink' => ['topology.channel_ends_twice', CallingBesideSink::class];
        yield 'zero deadline' => ['topology.call_deadline_zero', CallingZero::class];
        yield 'unkeyed, may not create' => ['topology.call_without_key', CallingUnkeyed::class];
        yield 'unread' => ['topology.call_response_unread', CallingUnread::class];
        yield 'once loop' => ['topology.call_outside_per_input_loop', CallingOnce::class];
    }

    /** @param class-string<\Flezha\Relay> $relay */
    #[DataProvider('refusals')]
    public function testTheRefusalsAreTheCores(string $code, string $relay): void
    {
        try {
            self::derive($relay::spec());
            self::fail("$relay was accepted");
        } catch (FlezhaException $e) {
            self::assertContains($code, array_column($e->details['issues'] ?? [['code' => $e->getCode()]], 'code'));
        }
    }

    public function testAPerInputLoopMayCall(): void
    {
        self::assertNotEmpty(self::derive(CallingPerInput::spec())['channels']);
    }

    public function testACallOnAnEntryChannelIsRefusedAsAnOutputThereIs(): void
    {
        try {
            $builder = new ChannelBuilder('on_entry');
            $builder->input('in')->call('p', deadlineMs: 5);
            self::fail('a call on an entry channel was accepted');
        } catch (FlezhaException $e) {
            self::assertSame(['topology.output_on_entry', 'in'], [$e->getCode(), $e->details['channel']]);
        }
    }

    public function testAnEmitOnACallingChannelLeavesOnePluginRequestPerValue(): void
    {
        [$dispatcher, $core] = self::dispatcherFor(CallingFactory::class);
        try {
            $effects = $dispatcher->answer(
                self::activation('call_factory', 'work') + ['items' => [self::input('"drop"'), self::input('"s1"')]],
            )['effects'];
        } finally {
            $core->free();
        }

        self::assertSame([], $effects[0]['outputs']);
        $request = $effects[1]['outputs'][0];
        self::assertSame(
            ['plugin', 'call_ask', 's1', 'req:s1'],
            [$request['target'], $request['plugin_channel'], $request['key'], $request['payload']],
        );
    }

    public function testTheResponseChannelDecodesTheEnvelopeWithTheCallsCodec(): void
    {
        $spec = CallingFactory::spec();
        $channel = array_values(array_filter($spec->channels, static fn ($c): bool => $c->name === 'call_ask.response'))[0];
        $envelope = json_encode([
            'call' => 'c', 'target' => 'agent-1', 'created' => true,
            'request' => base64_encode('req:s1'), 'value' => base64_encode('fine'),
        ], JSON_THROW_ON_ERROR);

        self::assertEquals(new Response('req:s1', 'fine', null, 'agent-1', true), ($channel->decode)($envelope));
    }

    public function testARoutedEndSendsEachValueWhereItsRoutedNames(): void
    {
        $chains = HostClassDecl::of(CallingRouted::spec())['channels'][1]['chains'];
        self::assertSame(
            ['link' => 'call', 'deadline_ms' => 5, 'create' => false, 'response' => 'call_route.response',
                'only' => ['pricing']],
            $chains[0][0],
        );
        [$dispatcher, $core] = self::dispatcherFor(CallingRouted::class);
        try {
            $effects = $dispatcher->answer(
                self::activation('call_routed', 'work') + ['items' => [self::input('"pricing-eu"')]],
            )['effects'];
        } finally {
            $core->free();
        }
        $request = $effects[0]['outputs'][0];
        self::assertSame(
            ['eu', '"pricing-eu"', ['flz.call' => 'pricing-eu', 'flz.call_channel' => 'quote']],
            [$request['key'], $request['payload'], $request['metadata']],
        );
        $channel = array_values(array_filter(
            CallingRouted::spec()->channels,
            static fn ($c): bool => $c->name === 'call_route.response',
        ))[0];
        $envelope = json_encode([
            'call' => 'c', 'target' => 'pricing-eu', 'created' => false,
            'request' => base64_encode('"q"'), 'value' => base64_encode('"ok"'),
        ], JSON_THROW_ON_ERROR);
        self::assertEquals(new Routed('', '', 'q'), ($channel->decode)($envelope)->request);
    }

    public function testAToolCallSplitsIntoRelayKeyAndValue(): void
    {
        $callable = [
            ['name' => 'pricing_quote', 'factory' => 'pricing', 'channel' => 'quote', 'argument' => null],
            ['name' => 'pricing_note', 'factory' => 'pricing', 'channel' => 'note', 'argument' => 'text'],
        ];
        self::assertEquals(
            new Routed('pricing-eu', 'quote', ['pair' => 'EURUSD'], 'eu'),
            Routed::fromTool($callable, 'pricing_quote', ['relay' => 'pricing-eu', 'key' => 'eu', 'pair' => 'EURUSD']),
        );
        self::assertEquals(
            new Routed('pricing-us', 'note', 'hi'),
            Routed::fromTool($callable, 'pricing_note', ['relay' => 'pricing-us', 'text' => 'hi']),
        );
        try {
            Routed::fromTool($callable, 'orders_take', []);
            self::fail('a name the list does not hold is refused');
        } catch (FlezhaException $refused) {
            self::assertSame(
                ['relay.not_allowed', ['only' => 'pricing', 'target' => 'orders_take']],
                [$refused->getCode(), $refused->details],
            );
        }
    }

    /** The fixture's timeout case and a payload that is no envelope, both read by the core. */
    public function testAnErrorCaseAndAMalformedPayloadReadThroughTheCore(): void
    {
        $path = $this->repositoryFile('test/fixtures/call_response_envelope.json');
        /** @var array{cases: list<array{name: string, payload: string, expect: array<string, mixed>}>} $fixture */
        $fixture = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        $case = array_values(array_filter($fixture['cases'], static fn (array $c): bool => $c['name'] === 'error_timeout'))[0];
        $expect = $case['expect'];
        $response = Response::decode($case['payload'], static fn (string $b): string => $b);

        self::assertSame(
            [$expect['target'], $expect['created'], base64_decode($expect['request'], true), $expect['error_code']],
            [$response->target, $response->created, $response->request, $response->error?->getCode()],
        );
        try {
            Response::decode('{"target":"t","created":false}', static fn (string $b): string => $b);
            self::fail('a payload that is no envelope is refused');
        } catch (FlezhaException $refused) {
            self::assertSame('call.malformed_response', $refused->getCode());
        }
    }

    /** @return array<string, mixed> */
    private static function derive(\Flezha\Graph\ClassSpec $spec): array
    {
        $core = Core::create();
        try {
            return Validate::spec($spec, $core);
        } finally {
            $core->free();
        }
    }
}

#[Tasklet\Spec(name: 'call_ask')]
final class CallAsk extends Tasklet
{
    public function run(mixed $input, Ctx $ctx): void
    {
        $ctx->emit($input);
    }
}

#[Relay(factoryId: 'call_back')]
final class CallingBack extends \Flezha\Relay
{
    public static function channels(ChannelBuilder $c): void
    {
        $c->input('in')->into(CallAsk::class)->named('quote')->call('pricing', deadlineMs: 500)->into(CallAsk::class);
    }
}

#[Relay(factoryId: 'call_factory')]
final class CallingFactory extends \Flezha\Relay
{
    public static function channels(ChannelBuilder $c): void
    {
        $c->input('in')->into(CallAsk::class)
            ->filter(static fn (mixed $line): bool => $line !== 'drop')
            ->map(static fn (mixed $line): string => "req:$line")
            ->keyBy(static fn (mixed $line): string => explode(':', $line)[1])
            ->call(
                factory: 'agent',
                deadlineMs: 60_000,
                create: false,
                channel: 'turn',
                answerChannel: 'reply',
                codec: ChannelCodec::Text,
            )
            ->into(CallAsk::class);
    }
}

#[Relay(factoryId: 'call_beside_sink')]
final class CallingBesideSink extends \Flezha\Relay
{
    public static function channels(ChannelBuilder $c): void
    {
        $c->input('in')->into(CallAsk::class)->output('out')->call('p', deadlineMs: 5)->into(CallAsk::class);
    }
}

#[Relay(factoryId: 'call_zero')]
final class CallingZero extends \Flezha\Relay
{
    public static function channels(ChannelBuilder $c): void
    {
        $c->input('in')->into(CallAsk::class)->call('p', deadlineMs: 0)->into(CallAsk::class);
    }
}

#[Relay(factoryId: 'call_unkeyed')]
final class CallingUnkeyed extends \Flezha\Relay
{
    public static function channels(ChannelBuilder $c): void
    {
        $c->input('in')->into(CallAsk::class)->call(factory: 'a', deadlineMs: 5, create: false)->into(CallAsk::class);
    }
}

#[Relay(factoryId: 'call_unread')]
final class CallingUnread extends \Flezha\Relay
{
    public static function channels(ChannelBuilder $c): void
    {
        $c->input('in')->into(CallAsk::class)->call('p', deadlineMs: 5);
    }
}

#[Relay(factoryId: 'call_once', run: 'steps')]
final class CallingOnce extends \Flezha\Relay
{
    public static function channels(ChannelBuilder $c): void
    {
        $c->input('in')->into(CallAsk::class)->call('p', deadlineMs: 5)->into(CallAsk::class);
    }
}

#[Relay(factoryId: 'call_per_input', run: ['steps' => ['each' => 'per_input']], maxDurationMs: 60_000)]
final class CallingPerInput extends \Flezha\Relay
{
    public static function channels(ChannelBuilder $c): void
    {
        $c->input('in')->into(CallAsk::class)->call('p', deadlineMs: 5)->into(CallAsk::class);
    }
}

#[Tasklet\Spec(name: 'call_route')]
final class CallRoute extends Tasklet
{
    public function run(mixed $input, Ctx $ctx): void
    {
        $ctx->emit(new Routed($input, 'quote', $input, 'eu'));
    }
}

#[Relay(factoryId: 'call_routed')]
final class CallingRouted extends \Flezha\Relay
{
    public static function channels(ChannelBuilder $c): void
    {
        $c->input('in')->into(CallRoute::class)->call(deadlineMs: 5, only: ['pricing'])->into(CallAsk::class);
    }
}
