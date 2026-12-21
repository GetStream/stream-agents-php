<?php

/**
 * A voice agent that talks with you on a Stream call in your browser.
 *
 * Jean joins a new call. The script prints a link to the call. Open the link. Then talk to
 * Jean. Ask about the weather to see Jean use `get_weather`.
 *
 * Stream runs speech-to-text, the LLM and text-to-speech. Only the tool runs in this
 * process. The script prints the conversation to stdout.
 *
 *     export STREAM_API_KEY=... STREAM_API_SECRET=...
 *     composer install
 *     php examples/voice/main.php
 *
 * When the script runs `$agent->sync()`, the SDK reads the agent from `agents/jean`. Set
 * `EXAMPLE_BASE_URL` to open the link on a different deployment of the demo page.
 */

declare(strict_types=1);

require __DIR__ . '/../../vendor/autoload.php';

use GetStream\Agents\Agent;
use GetStream\Agents\Pipeline;
use GetStream\Agents\Tools;
use GetStream\Agents\Worker\SessionEvent;

function onParticipantJoined(SessionEvent $event): void
{
    $participant = $event->data['participant'] ?? null;
    if (!is_array($participant)) {
        return;
    }
    $name = $participant['name'] ?? '';
    $userId = $participant['user_id'] ?? '';
    $who = is_string($name) && $name !== '' ? $name : (is_string($userId) ? $userId : '');
    echo "{$who} is on the call\n";
}

function onHeard(SessionEvent $event): void
{
    echo "caller: {$event->text()}\n";
}

function onResponded(SessionEvent $event): void
{
    if ($event->text() !== '') {
        echo "jean:   {$event->text()}\n";
    }
}

function onToolRan(SessionEvent $event): void
{
    $tool = $event->data['tool'] ?? '';
    echo '        (ran ' . (is_string($tool) ? $tool : '') . ")\n";
}

function onError(SessionEvent $event): void
{
    fwrite(STDERR, "error: {$event->error()}\n");
}

// Jean runs on Stream. Stream runs the speech-to-text model, the LLM and the text-to-speech
// model. When Jean joins the call, Jean says the greeting exactly as it is written here. The
// LLM does not change the greeting.
$agent = new Agent(
    config: 'jean',
    folder: __DIR__ . '/agents/jean',
    instructions: 'You are Jean, a voice assistant. Be brief and warm, and answer in one or two sentences.',
    pipeline: new Pipeline(
        llm: 'gemini/gemini-3.8-flash',
        stt: 'deepgram/flux-general-en',
        tts: 'cartesia/sonic-preview',
        greeting: "Hey, I'm Jean. What can I do for you?",
    ),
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

// Upload agents/jean to Stream. Jean then uses the tool group and the subagent from
// agents/jean on this call. If the files are the same as they were at the last sync, the SDK
// does not upload them again.
$agent->sync();

echo "Jean joins a new Stream call.\n";
// Create a new call. Then make Jean join it. join() returns when Jean is on the call.
$session = $agent->join();
try {
    // The link contains a user token. Do not write the link to logs.
    echo "\n";
    echo "  Open this link to talk to Jean:\n";
    echo "  {$agent->monitorUrl($session)}\n";
    echo "\n";

    // Print a line when a caller joins the call. Print a line when the caller speaks, when
    // Jean replies or when a tool runs. Print each error to stderr. The loop ends when the
    // call ends.
    foreach ($session->watch() as $event) {
        match ($event->kind) {
            'participant_joined' => onParticipantJoined($event),
            'heard' => onHeard($event),
            'responded' => onResponded($event),
            'tool_ran' => onToolRan($event),
            'error' => onError($event),
            default => null,
        };
    }
    echo "The call ended.\n";
} finally {
    $session->close();
}
