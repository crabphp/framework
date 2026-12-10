# AI applications

- [Introduction](#introduction)
- [Which to use](#which-to-use)
- [Relaying a model's reply](#relaying-a-models-reply)
    - [Before the first word](#before-the-first-word)
    - [When the reader leaves](#when-the-reader-leaves)
- [Long work and conversations](#long-work-and-conversations)
- [In tests](#in-tests)

## Introduction

AI apps spend most of their time waiting: for the next token from a model, a tool call to finish, or a person to approve a step. Crab waits on the event loop so workers keep serving other requests in the meantime, and offers dedicated primitives for each pattern:

- **Streaming tokens to the browser:** Return a generator from an action. Each yielded value goes out immediately as a server-sent event (SSE). See [Streaming](responses.md#streaming).
- **Streaming from a model's API:** Use the HTTP client's `stream()` method to read upstream SSE events one by one. See [Streaming answers](http-client.md#streaming-answers).
- **Multi-step workflows that shouldn't restart from scratch:** Use [crabphp/runs](https://github.com/crabphp/runs) for agents that plan, search, and write. Each step's result is persisted, so crashes, deploys, or failed API calls resume where they left off. A run can even wait days for human approval without tying up a worker.
- **Stateful conversations:** Use [crabphp/actors](https://github.com/crabphp/actors) for per-user assistants. Each customer gets an actor that processes messages one at a time and keeps conversation history in memory.

This page shows when to use each tool and how they fit together.

## Which to use

| Workload | Use | Why |
| --- | --- | --- |
| A chat reply or summary the user watches live | A generator action relaying `stream()` | Takes seconds; the user sees tokens as they arrive, and disconnecting cancels the model call |
| One background model call (tagging, translation) | A [job](queues.md) | Single step; if it fails, retrying is the entire task |
| Multiple model or tool calls in sequence | A [run](https://github.com/crabphp/runs), one step per call | If step 5 fails, you don't re-run and re-pay for steps 1–4 |
| Anything waiting on a human or sleeping for hours | A run with `await()` or `sleep()` | Waiting doesn't tie up a worker and survives deploys |
| A multi-step run the user watches live | A run plus a generator action following it | Work keeps going if the browser closes, while the page shows live progress |
| A multi-turn conversation across requests | An [actor](https://github.com/crabphp/actors) per user | Ordered, one message at a time, with history in memory instead of reloading from the database |

## Relaying a model's reply

To relay a model's stream to the browser, call `stream()` on the HTTP client, loop over its events, and yield what the client needs:

```php
use Crab\Contracts\HttpClient\Client;
use Crab\Http\HttpException;

final readonly class AskAssistant
{
    public function __construct(private Client $http)
    {
    }

    public function handle(#[Fields(['question' => 'string'])] Data $input, Request $request): \Generator
    {
        $reply = $this->http->timeout(120)->stream('POST', 'https://api.example.com/v1/chat',
            json: ['messages' => [['role' => 'user', 'content' => $input->question]], 'stream' => true],
            cancellation: $request->cancellation(),
        );
        if (!$reply->ok()) {
            throw new HttpException(502, 'The assistant is not answering.');
        }

        return (function () use ($reply): \Generator {
            foreach ($reply->events() as $event) {
                if ($event->data === '[DONE]') {
                    break;
                }
                yield ['token' => $event->json()['choices'][0]['delta']['content'] ?? ''];
            }
            yield 'done' => [];
        })();
    }
}
```

The browser reads it with `EventSource` for a `GET`, or with `fetch()` and a reader for a `POST`:

```sh
curl -N -X POST localhost:8080/assistant -H 'Content-Type: application/json' -d '{"question":"a blue mug"}'
# data: {"token":"Try "}
# data: {"token":"the "}
# ...
# event: done
# data: []
```

Tokens are sent only as fast as the browser reads them. If the client is slow, the generator pauses and applies backpressure to the upstream model response (buffering at most 256 KB), so memory never piles up no matter how many streams a worker relays.

### Before the first word

A generator only runs once the response starts streaming—after HTTP headers and status are already sent—so throwing inside it can't produce an HTTP error response; it just cuts the stream short. Do anything that might fail before your first `yield`. In the example above, `handle()` isn't a generator itself: it calls the model first, returns `502` if the upstream API fails, and only then returns the generator. Input [validation](validation.md) runs before `handle()`, so an empty question still returns `422` as usual.

Once streaming has started, report errors as custom events (such as `yield 'error' => ['message' => ...]`) so the frontend can handle them cleanly.

### When the reader leaves

If the client disconnects, the generator stops at its `yield` and `$request->cancellation()` is triggered. That aborts the upstream model call immediately so you stop paying for unused tokens. Pass that cancellation token to every async call your generator awaits.

A stream stays open as long as data keeps flowing. If it goes idle for 30 seconds, it times out—so if a reasoning model thinks for longer before its first token, yield a heartbeat event in the meantime, like `yield 'thinking' => []`.

## Long work and conversations

Durable multi-step workflows and stateful conversations live in dedicated packages, each with its own AI guide:

- **[Runs](https://github.com/crabphp/runs#in-ai-applications):** Save each step of an agent's plan, searches, and report so a failure on step 7 doesn't re-run steps 1–6. Supports human-in-the-loop pauses with `await()` and live progress streaming.
- **[Actors](https://github.com/crabphp/actors#in-ai-applications):** Give each user a dedicated assistant that processes messages in order and keeps conversation history in memory.

Actors and Runs pair well together: the actor handles the ongoing conversation and kicks off a run for durable work that must not be lost, like placing an order.

## In tests

`FakeClient` answers for the model, with a reply in server-sent events, and the test's `events()` reads the action's stream back:

```php
use Crab\Contracts\HttpClient\Client;
use Crab\HttpClient\FakeClient;
use Crab\Testing\Api;

$this->app->container->instance(Client::class, new FakeClient([
    'POST https://api.example.com/v1/chat' => FakeClient::response(200,
        "data: {\"choices\":[{\"delta\":{\"content\":\"Hi\"}}]}\n\ndata: [DONE]\n\n",
        ['Content-Type' => 'text/event-stream'],
    ),
]));

$response = (new Api($this->app))->post('/assistant', ['question' => 'a blue mug'])->assertStatus(200);

self::assertSame([
    ['event' => 'message', 'data' => ['token' => 'Hi']],
    ['event' => 'done', 'data' => []],
], $response->events());
```

A run is tested by running the queue's jobs, with a `FrozenClock` to end its sleeps; see [its package's tests](https://github.com/crabphp/runs#in-tests).
