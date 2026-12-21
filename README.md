# Stream Agents PHP SDK

<p align="center">
  <a href="https://github.com/GetStream/stream-agents-php/actions/workflows/ci.yml"><img src="https://github.com/GetStream/stream-agents-php/actions/workflows/ci.yml/badge.svg" alt="CI" /></a>
  <a href="https://packagist.org/packages/getstream/stream-agents"><img src="https://img.shields.io/packagist/v/getstream/stream-agents" alt="Packagist" /></a>
  <a href="https://www.php.net"><img src="https://img.shields.io/badge/PHP-8.4%2B-777BB4" alt="PHP 8.4+" /></a>
</p>

The PHP SDK for [Stream Agents](https://github.com/GetStream/Agents), an open source framework for
text and voice agents.

* **Build quickly.** Build agents for support, legal, healthcare and other domains. Give your
  coding agent the Stream skills from [getstream.io/SKILL.md](https://getstream.io/SKILL.md).
* **Sovereign AI.** You are not locked in to one model, database or memory provider. Change
  to a better model when it is released, to a cheaper open model, or to your own model.
* **Performance and edge.** The backend is written in Go. The hosted version runs on an edge
  network around the world and uses WARP for fast audio.

## Quick Links

- [Quickstart](https://getstream.io/agents/docs/quickstart/?server=php): build an agent and
  connect an app to it
- [Documentation](https://getstream.io/agents/docs/?server=php): agents, sessions, tools,
  connectors and auth
- [Examples](#more-examples)
- [Tool calling and dispatch](https://getstream.io/agents/docs/tool-calling-and-dispatch/?server=php)
- [PHP SDK guide](https://getstream.io/agents/docs/php/?server=php)
- [getstream.io/SKILL.md](https://getstream.io/SKILL.md): skills that teach Claude Code, Cursor
  or Codex to build with Stream
- [MCP server](https://getstream.io/cli/docs/mcp/): gives your coding agent access to your Stream
  apps

## Installation

```bash
composer require getstream/stream-agents amphp/websocket-client amphp/http-client-psr7
```

The `amphp` packages are optional, but the Quickstart needs them. `amphp/websocket-client` is
necessary for the session socket, which streams replies and sends tool calls to your process.
With `amphp/http-client-psr7`, an HTTP request from a worker does not block the other calls of
the worker.

## Requirements

- PHP 8.4 or later
- The API key and secret of a Stream app

## Quickstart

### 1. Set the credentials

Export the API key and secret of your Stream app:

```bash
export STREAM_API_KEY=your_api_key
export STREAM_API_SECRET=your_api_secret
```

### 2. Create an agent and open a session

Create the directory `agents/myagent` with an `agent.yaml` file:

```yaml
name: myagent
description: A support agent that answers questions about orders.
```

Put the system prompt in `agents/myagent/instructions.md`. Then create the agent, sync it and open
a session:

```php
<?php

require __DIR__ . '/vendor/autoload.php';

use GetStream\Agents\Agent;

$agent = new Agent(config: 'myagent', folder: __DIR__ . '/agents/myagent');
$agent->sync();

$session = $agent->chat();
```

`new Agent` loads the agent from the directory, and `sync` uploads that directory to Stream.
`config` names the agent config that the session starts from, so the session uses what you
synced. Call `$session->close()` when the conversation ends.

### 3. Send a message

Open the session socket with `watch`, then ask the agent a question and print the reply as it
arrives:

```php
$watch = $session->watch();

$response = $session->responses->create('Where is order 1042?');
foreach ($response->textStream() as $chunk) {
    echo $chunk;
}
echo "\n";
```

Open the watch before `create`: the reply streams over the watch, and the watch runs your tools
in this process.

### 4. Add a tool

A PHP tool is a callable that you register on the agent with a name and a description. A JSON
Schema in `parameters` describes the tool's arguments. When every argument is a string,
`Tools::strings` writes the schema from a description of each argument:

```php
use GetStream\Agents\Tools;

// Add this code after sync() in step 2, before chat().
$agent->tools->register(
    name: 'lookup_order',
    description: 'Look up an order by its number',
    parameters: Tools::strings(['order_id' => 'the order number, e.g. 1042']),
    run: fn (array $args): string => "Order {$args['order_id']} shipped yesterday.",
);
```

Then add the tool to a tool group in `agent.yaml`:

```yaml
tools:
  - name: orders
    tools: [lookup_order]
```

When the model calls `lookup_order`, the watch from step 3 calls your function and sends the
result back to the model. The function runs in your service, so a tool can read your database or
call your internal APIs. If no tool group contains the tool, `chat()` throws a `RouterException`
with 400 `tool_not_configured`. See
[Tool calling and dispatch](https://getstream.io/agents/docs/tool-calling-and-dispatch/?server=php).

### 5. Call the agent

`join` starts a voice session, and the agent joins a Stream call. Open the link from `monitorUrl`
in a browser to talk to the agent:

```php
$voice = $agent->join();
echo $agent->monitorUrl($voice), "\n";

$voice->watch()->wait();
```

`wait` keeps the process running and runs the agent's tools until the session ends.

### 6. Create a user token

Client SDKs connect to Stream as a user, with a user token. Create the token on your backend: the
app's secret signs it, and the secret must not reach the device.

```php
use GetStream\Agents\Client;

$client = new Client();
$token = $client->createUserToken('user-42');
echo $token, "\n";
```

## More Examples

- [text](https://github.com/GetStream/stream-agents-php/tree/main/examples/text): a text agent
  that replies to your questions in the terminal.
- [voice](https://github.com/GetStream/stream-agents-php/tree/main/examples/voice): a voice agent
  that talks with you on a Stream call in your browser.

## What else is in the box

- **Agents as code.** Keep the agent's config, instructions, skills, knowledge and simulations in
  a directory next to your code. Review changes in pull requests, and ship them with `sync`. See
  [Creating an agent](https://getstream.io/agents/docs/creating-an-agent/?server=php).
- **Dispatch workers.** Run your tools, and answer the chats and phone calls that users start,
  from a worker on your own servers. The worker connects out to Stream, so you open no ports. See
  [Tool calling and dispatch](https://getstream.io/agents/docs/tool-calling-and-dispatch/?server=php).
- **Conversation history.** Users come back to their conversations: list, search and resume
  them. Fork a conversation to try it again with a different model or agent. See
  [Session history and forking](https://getstream.io/agents/docs/session-history-and-forking/?server=php).
- **Telephony.** Let the agent answer and make phone calls. See
  [Telephony](https://getstream.io/agents/docs/telephony/?server=php).
- **Model routing.** One API for LLMs, speech to text, text to speech, speech to speech and
  search. A route tries its preferred model first and fails over to the next one when it is down.
  Change the model in the config, not in the code. See
  [Routers](https://getstream.io/agents/docs/router-intro/?server=php).
- **Spend limits and usage.** Cap what the organization, an app, an API key, a user or a team can
  spend in a day, a week or a month. Read what each of them spent against its limits. See
  [Spend limits](https://getstream.io/agents/docs/spend-limits/?server=php).
- **Per-user connections.** Let each user connect their own Linear or Google account from your
  app: your backend starts the OAuth sign-in, and the agent then acts as that user. Connect the
  company's account once for all users. See
  [User connection](https://getstream.io/agents/docs/connectors/user-connection/?server=php).

## Development

See [AGENTS.md](https://github.com/GetStream/stream-agents-php/blob/main/AGENTS.md) for the
layout, the tests, the code generation and the releases.

## License

Apache 2.0. See [LICENSE](LICENSE).
