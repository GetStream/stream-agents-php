<?php

/**
 * A text agent that replies to your questions in the terminal.
 *
 * Type a question. Then press Enter. Jean replies in text, and uses `get_weather` when you
 * ask about the weather. Press Ctrl-D to quit.
 *
 *     export STREAM_API_KEY=... STREAM_API_SECRET=...
 *     composer install
 *     php examples/text/main.php
 *
 * When the script runs `$agent->sync()`, the SDK reads the agent from `agents/jean`.
 */

declare(strict_types=1);

require __DIR__ . '/../../vendor/autoload.php';

use GetStream\Agents\Agent;
use GetStream\Agents\Exception\RealtimeException;
use GetStream\Agents\Pipeline;
use GetStream\Agents\Session;
use GetStream\Agents\Tools;

/**
 * Yield each line you type, until you press Ctrl-D. Blank lines are skipped.
 *
 * @return Generator<int, string>
 */
function readQuestions(): Generator
{
    while (($line = fgets(STDIN)) !== false) {
        $question = trim($line);
        if ($question !== '') {
            yield $question;
        }
    }
}

/**
 * Send the question to the agent. Then print each part of the reply when it arrives.
 */
function ask(Session $session, string $question): void
{
    $response = $session->responses->create($question);
    try {
        foreach ($response->events() as $event) {
            if ($event->kind === 'response_delta') {
                echo $event->text();
            } elseif ($event->kind === 'responded') {
                echo "\n";
            }
        }
    } catch (RealtimeException $failed) {
        // The SDK throws an error from Stream as a RealtimeException.
        fwrite(STDERR, "error: {$failed->getMessage()}\n");
    }
}

// Jean runs on Stream. `config` is the name of the agent on Stream. `pipeline` selects the
// LLM for this conversation.
$agent = new Agent(
    config: 'jean',
    folder: __DIR__ . '/agents/jean',
    instructions: 'You are Jean, a friendly assistant. Keep answers to a sentence or two.',
    pipeline: new Pipeline(llm: 'llm-fast'),
    // Stream adds the label customer_id=123 to the cost of each request. Jean recalls only
    // the memories of the user 123.
    costTracking: ['customer_id' => '123'],
    memoryFilter: ['user_id' => '123'],
);

// Register get_weather so that the LLM can use it. The tool runs in this process. Stream
// accepts only a tool that is in a tool group. In agent.yaml, the tool group `weather`
// contains get_weather.
$agent->tools->register(
    name: 'get_weather',
    description: 'Get the current weather for a location',
    parameters: Tools::strings(['location' => 'the city and state, for example Boulder, CO']),
    run: function (array $args): string {
        $location = is_string($args['location'] ?? null) ? $args['location'] : '';
        return "It is 20 degrees and sunny in {$location}.";
    },
);

// Upload agents/jean to Stream. Jean then uses the tool group from agents/jean in this
// conversation. If the files are the same as they were at the last sync, the SDK does not
// upload them again.
$agent->sync();

// Start a text conversation. Jean does not join a call.
$session = $agent->chat();
try {
    // Open the session socket before the first question. The reply streams over the socket.
    // When the LLM uses get_weather, the SDK runs the tool in this process.
    $watch = $session->watch();

    echo "Ask Jean something. Press Ctrl-D to quit.\n";
    foreach (readQuestions() as $question) {
        ask($session, $question);
    }
} finally {
    // Stop the conversation when you press Ctrl-D.
    $session->close();
}
