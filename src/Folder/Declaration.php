<?php

declare(strict_types=1);

namespace GetStream\Agents\Folder;

use GetStream\Agents\Exception\ConfigurationException;
use GetStream\Agents\Folder;
use GetStream\Agents\Generated\AgentDispatch;
use GetStream\Agents\Generated\ChildAgent;
use GetStream\Agents\Generated\DispatchSetting;
use GetStream\Agents\Generated\FloorControl;
use GetStream\Agents\Generated\Greeting;
use GetStream\Agents\Generated\GreetingMode;
use GetStream\Agents\Generated\SandboxOptions;
use GetStream\Agents\Generated\SessionToolApproval;
use GetStream\Agents\Generated\SessionVideo;
use GetStream\Agents\Generated\ToolDefinition;
use GetStream\Agents\Generated\ToolGroup;
use GetStream\Agents\Generated\ToolLoading;

/**
 * What agent.yaml declares: what the agent is called and what it runs on.
 *
 * A field left out leaves whatever the stored config already has, so a model chosen in the
 * dashboard survives a sync that says nothing about it.
 */
final readonly class Declaration
{
    private const array STRINGS = ['name', 'description', 'mode', 'stt', 'tts', 'voice', 'llm', 'harness', 'subagent', 'search', 'sandbox'];
    private const array LISTS = ['keyterms'];
    private const array AGENT_KEYS = ['config', 'tool', 'description', 'timeout_ms', 'max_tool_rounds'];
    private const array TOOL_GROUP_KEYS = ['name', 'tools', 'loading', 'output_retention', 'definitions'];
    private const array TOOL_DEFINITION_KEYS = ['name', 'description', 'parameters', 'display_title', 'approval'];
    private const array TOOL_APPROVAL_KEYS = ['title', 'message', 'reason_argument', 'allow_title', 'decline_title'];
    private const string TOOL_GROUP_NAME_FORM = 'name is a lowercase letter, then up to 62 lowercase letters, digits, - or _';
    private const string TOOL_OUTPUT_RETENTION_FORM = 'output_retention is none, a number of hours such as 12h, or a number of days such as 30d';

    /**
     * @param ?string $sts null when the declaration says nothing, empty when it turns it off
     * @param string $voice the voice the agent speaks in: a provider's own voice id, or one of your voices by id or by
     *     the name you gave it. Prefix it with `custom:` to mean only yours. A native (sts) agent
     *     takes the vendor's own voice name instead
     * @param list<string> $keyterms
     * @param array<string, string> $tags
     * @param ?list<Connector> $connectors null when the declaration says nothing, which leaves
     *     the stored bindings; empty when it lists none, which removes them
     * @param ?list<ToolGroup> $tools The groups of SDK functions that the agent can call. This
     *     is null when agent.yaml has no tools setting or a null one. Then the stored groups do
     *     not change. This is empty for `tools: []`. Then the router removes the stored groups.
     * @param ?list<ChildAgent> $agents The app's other text agents this one may hand work to,
     *     each offered to its model as a tool. Null leaves the stored list; empty removes it.
     * @param ?SandboxOptions $sandboxOptions how the sandbox is built and what code in it may
     *     reach; outbound network is blocked unless network or an allow list opens it
     * @param ?FloorControl $floorControl the model that controls the agent's floor, and how long
     *     a caller may wait once they stop (max_wait_ms), as written: null when the declaration
     *     says nothing, which leaves the stored choice; empty for no choice again, which the
     *     router's default rules; {model: flow-controller} keeps the flow controller
     */
    public function __construct(
        public string $name = '',
        public string $description = '',
        public string $mode = '',
        public string $stt = '',
        public string $tts = '',
        public ?string $sts = null,
        public string $voice = '',
        public string $llm = '',
        public string $harness = '',
        public string $subagent = '',
        public string $search = '',
        public ?Greeting $greeting = null,
        public string $sandbox = '',
        public array $keyterms = [],
        public array $tags = [],
        public ?SessionVideo $video = null,
        public ?AgentDispatch $dispatch = null,
        public ?array $connectors = null,
        public ?array $tools = null,
        public ?array $agents = null,
        public ?SandboxOptions $sandboxOptions = null,
        public ?FloorControl $floorControl = null,
    ) {
    }

    /**
     * Reads agent.yaml, parsed. A key nobody knows is refused rather than dropped, since a
     * misspelt llm that goes quietly is a config running on a model the file does not name.
     *
     * @param mixed $mapped the same file parsed with Yaml::PARSE_OBJECT_FOR_MAP, which
     *     `connectors` is read from: there `{}` is an object and not an empty list, so it is
     *     refused rather than sent as [] and wiping the stored bindings. `floor_control` is read
     *     from it too, where `{}` is no choice, the router's default, and `[]` is not a mapping
     */
    public static function fromYaml(mixed $parsed, mixed $mapped): self
    {
        if ($parsed === null) {
            return new self();
        }
        if (!is_array($parsed) || array_is_list($parsed)) {
            throw new ConfigurationException('agent.yaml is a mapping of settings');
        }

        $values = [];
        $connectors = null;
        $tools = null;
        $agents = null;
        $floorControl = null;
        foreach ($parsed as $key => $value) {
            $key = (string) $key;
            if (in_array($key, self::STRINGS, true)) {
                $values[$key] = self::scalar($key, $value);
            } elseif ($key === 'sts') {
                $values['sts'] = $value === null ? null : self::scalar($key, $value);
            } elseif ($key === 'greeting') {
                $values['greeting'] = self::greeting($value);
            } elseif (in_array($key, self::LISTS, true)) {
                $values[$key] = self::strings($key, $value);
            } elseif ($key === 'tags') {
                $values['tags'] = self::tags($value);
            } elseif ($key === 'video') {
                $values['video'] = self::video($value);
            } elseif ($key === 'dispatch') {
                $values['dispatch'] = self::dispatch($value);
            } elseif ($key === 'sandbox_options') {
                $values['sandbox_options'] = self::sandboxOptions($value);
            } elseif ($key === 'plugins') {
                self::refuseReplaced($mapped instanceof \stdClass ? $mapped->plugins : $value);
            } elseif ($key === 'connectors') {
                $connectors = self::connectors($mapped instanceof \stdClass ? $mapped->connectors : $value);
            } elseif ($key === 'tools') {
                $tools = self::tools($mapped instanceof \stdClass ? $mapped->tools : $value);
            } elseif ($key === 'agents') {
                $agents = self::agents($mapped instanceof \stdClass ? $mapped->agents : $value);
            } elseif ($key === 'floor_control') {
                $floorControl = self::floorControl($mapped instanceof \stdClass ? $mapped->floor_control : $value);
            } else {
                throw new ConfigurationException("\"{$key}\" is not something agent.yaml declares");
            }
        }

        return new self(
            name: self::pick($values, 'name'),
            description: self::pick($values, 'description'),
            mode: self::pick($values, 'mode'),
            stt: self::pick($values, 'stt'),
            tts: self::pick($values, 'tts'),
            sts: array_key_exists('sts', $values) && is_string($values['sts']) ? $values['sts'] : null,
            voice: self::pick($values, 'voice'),
            llm: self::pick($values, 'llm'),
            harness: self::pick($values, 'harness'),
            subagent: self::pick($values, 'subagent'),
            search: self::pick($values, 'search'),
            greeting: ($values['greeting'] ?? null) instanceof Greeting ? $values['greeting'] : null,
            sandbox: self::pick($values, 'sandbox'),
            keyterms: self::pickList($values, 'keyterms'),
            tags: self::pickTags($values),
            video: ($values['video'] ?? null) instanceof SessionVideo ? $values['video'] : null,
            dispatch: ($values['dispatch'] ?? null) instanceof AgentDispatch ? $values['dispatch'] : null,
            connectors: $connectors,
            tools: $tools,
            agents: $agents,
            sandboxOptions: ($values['sandbox_options'] ?? null) instanceof SandboxOptions ? $values['sandbox_options'] : null,
            floorControl: $floorControl,
        );
    }

    /**
     * Refuses a `plugins` that names anything: connectors replaced it. An empty or null one was
     * never sent, so the file loads as it did.
     */
    private static function refuseReplaced(mixed $value): void
    {
        if ($value !== null && $value !== []) {
            throw new ConfigurationException('plugins is no longer read: plugins were replaced by connectors, so name the provider under connectors');
        }
    }

    private static function scalar(string $key, mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (!is_scalar($value)) {
            throw new ConfigurationException("{$key} is a single value");
        }
        return is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
    }

    /**
     * @return list<string>
     */
    private static function strings(string $key, mixed $value): array
    {
        if ($value === null) {
            return [];
        }
        if (!is_array($value) || !array_is_list($value)) {
            throw new ConfigurationException("{$key} is a list");
        }
        return array_map(static fn (mixed $each): string => self::scalar($key, $each), $value);
    }

    /**
     * @return array<string, string>
     */
    private static function tags(mixed $value): array
    {
        if ($value === null) {
            return [];
        }
        if (!is_array($value) || (array_is_list($value) && $value !== [])) {
            throw new ConfigurationException('tags is a mapping of labels');
        }
        $tags = [];
        foreach ($value as $name => $label) {
            $tags[(string) $name] = self::scalar('tags', $label);
        }
        return $tags;
    }

    private static function video(mixed $value): SessionVideo
    {
        if ($value === null) {
            $value = [];
        }
        if (!is_array($value) || (array_is_list($value) && $value !== [])) {
            throw new ConfigurationException('video is a mapping');
        }
        $source = null;
        $frames = 0;
        foreach ($value as $key => $each) {
            if ($key === 'source') {
                $source = self::scalar('video.source', $each);
            } elseif ($key === 'max_frames') {
                if (!is_int($each) && $each !== null) {
                    throw new ConfigurationException('video.max_frames must be an integer from 1 to 8');
                }
                $frames = $each ?? 0;
            } else {
                throw new ConfigurationException("\"video.{$key}\" is not something agent.yaml declares");
            }
        }
        // Zero reads as one, the way the Go SDK reads it.
        $frames = $frames === 0 ? 1 : $frames;
        if ($frames < 1 || $frames > 8) {
            throw new ConfigurationException('video.max_frames must be an integer from 1 to 8');
        }
        return new SessionVideo(maxFrames: $frames, source: $source === '' ? null : $source);
    }

    /**
     * Reads the greeting that the agent says when it joins a call. The greeting is a string, or a
     * mapping with the keys `text` and `mode`. The mode is `exact` or `variation`. If a greeting has no
     * mode, the mode is `variation`, as in the Go SDK.
     */
    private static function greeting(mixed $value): ?Greeting
    {
        if ($value === null) {
            return null;
        }
        if (!is_array($value)) {
            return new Greeting(text: self::scalar('greeting', $value), mode: GreetingMode::Variation);
        }
        if (array_is_list($value) && $value !== []) {
            throw new ConfigurationException('greeting must be a string, or a mapping with the keys "text" and "mode"');
        }
        $text = '';
        $mode = null;
        foreach ($value as $key => $each) {
            if ($key === 'text') {
                $text = self::scalar('greeting.text', $each);
            } elseif ($key === 'mode') {
                $named = self::scalar('greeting.mode', $each);
                $mode = $named === '' ? null : (GreetingMode::tryFrom($named) ?? $named);
            } else {
                throw new ConfigurationException("\"greeting.{$key}\" is not something agent.yaml declares");
            }
        }
        return new Greeting(text: $text, mode: $mode ?? GreetingMode::Variation);
    }

    /**
     * Null when the key has no value, which sends nothing; a list, even an empty one, is the
     * whole of the agent's bindings.
     *
     * @return ?list<Connector>
     */
    private static function connectors(mixed $value): ?array
    {
        if ($value === null) {
            return null;
        }
        if (!is_array($value) || !array_is_list($value)) {
            throw new ConfigurationException('connectors must be a list');
        }
        return array_map(Connector::fromYaml(...), $value);
    }

    /**
     * The app's other text agents this one may hand work to, each offered to its model as a tool.
     * The input is parsed with mappings as objects, so `{}` is refused rather than sent as `[]`.
     * Null leaves the stored list; `[]` removes it.
     *
     * @return ?list<ChildAgent>
     */
    private static function agents(mixed $value): ?array
    {
        if ($value === null) {
            return null;
        }
        if (!is_array($value) || !array_is_list($value)) {
            throw new ConfigurationException('agents should be a list');
        }
        return array_map(self::childAgent(...), $value);
    }

    private static function childAgent(mixed $item): ChildAgent
    {
        if (!$item instanceof \stdClass) {
            throw new ConfigurationException('agents: each one is a mapping with a config and a tool');
        }
        $fields = self::fields($item, self::AGENT_KEYS, 'agents');
        $config = self::childAgentText($fields, 'config');
        $tool = self::childAgentText($fields, 'tool');
        if ($config === null || $tool === null) {
            throw new ConfigurationException('agents: each one is a mapping with a config and a tool');
        }
        return new ChildAgent(
            config: $config,
            tool: $tool,
            description: self::childAgentText($fields, 'description'),
            timeoutMs: self::childAgentInt($fields, 'timeout_ms'),
            maxToolRounds: self::childAgentInt($fields, 'max_tool_rounds'),
        );
    }

    /**
     * @param array<mixed> $fields
     */
    private static function childAgentText(array $fields, string $key): ?string
    {
        $value = $fields[$key] ?? null;
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value)) {
            throw new ConfigurationException("agents.{$key} must be a string");
        }
        return $value;
    }

    /**
     * @param array<mixed> $fields
     */
    private static function childAgentInt(array $fields, string $key): ?int
    {
        $value = $fields[$key] ?? null;
        if ($value === null) {
            return null;
        }
        if (!is_int($value)) {
            throw new ConfigurationException("agents.{$key} must be an integer");
        }
        return $value;
    }

    /**
     * The groups of SDK functions that the agent can call. The input is the file, parsed with
     * mappings as objects. Thus the code refuses `{}` and does not send it as []. An empty list
     * [] removes the stored groups. The old tools mapping is refused, and the refusal tells
     * where each of its settings moved. The code also reads the definitions of each group. This
     * code checks only the form. The router checks the range of output_retention and the names
     * that two groups use. The router also checks the definitions: the name against the tools of
     * the group, a second definition of one name, the sizes and a blank approval title.
     *
     * @return ?list<ToolGroup>
     */
    private static function tools(mixed $value): ?array
    {
        if ($value === null) {
            return null;
        }
        if ($value instanceof \stdClass) {
            throw new ConfigurationException('tools is a list of groups, each with a name and its tools, such as - {name: booking, loading: full, tools: [lookup_booking]}; progressive: true is now loading: summary, and output_retention moves onto each group');
        }
        if (!is_array($value) || !array_is_list($value)) {
            throw new ConfigurationException('tools must be a list of groups');
        }
        return array_map(self::toolGroup(...), $value);
    }

    private static function toolGroup(mixed $group): ToolGroup
    {
        if (!$group instanceof \stdClass) {
            throw new ConfigurationException('a tool group is a mapping with a name and its tools');
        }
        $fields = self::fields($group, self::TOOL_GROUP_KEYS, 'tool group');
        $name = $fields['name'] ?? null;
        if ($name === null || $name === '') {
            throw new ConfigurationException('a tool group needs a name');
        }
        if (!is_string($name) || preg_match('/^[a-z][a-z0-9_-]{0,62}$/D', $name) !== 1) {
            throw new ConfigurationException(is_scalar($name)
                ? 'tool group "' . self::shown($name) . '": ' . self::TOOL_GROUP_NAME_FORM
                : 'a tool group ' . self::TOOL_GROUP_NAME_FORM);
        }
        $written = $fields['tools'] ?? null;
        if (!is_array($written) || $written === []) {
            throw new ConfigurationException("tool group \"{$name}\" names no tools");
        }
        $tools = [];
        foreach ($written as $tool) {
            if (!is_string($tool)) {
                throw new ConfigurationException("tool group \"{$name}\" should name its tools as text");
            }
            $tools[] = $tool;
        }
        $loading = $fields['loading'] ?? null;
        $listed = is_string($loading) ? ToolLoading::tryFrom($loading) : null;
        if ($listed === null && $loading !== null && $loading !== '') {
            throw new ConfigurationException("tool group \"{$name}\": loading is full, summary, deferred"
                . (is_scalar($loading) ? ', not "' . self::shown($loading) . '"' : ''));
        }
        $retention = $fields['output_retention'] ?? null;
        if ($retention === '') {
            $retention = null;
        }
        if ($retention !== null && (!is_string($retention) || preg_match('/^(none|[1-9][0-9]*[hd])$/D', $retention) !== 1)) {
            throw new ConfigurationException("tool group \"{$name}\": " . self::TOOL_OUTPUT_RETENTION_FORM
                . (is_scalar($retention) ? ', not "' . self::shown($retention) . '"' : ''));
        }

        $definitions = $fields['definitions'] ?? null;
        if ($definitions === '') {
            $definitions = null;
        }
        if ($definitions !== null && (!is_array($definitions) || !array_is_list($definitions))) {
            throw new ConfigurationException("tool group \"{$name}\": definitions must be a list, one mapping for each function");
        }

        return new ToolGroup(
            name: $name,
            tools: $tools,
            loading: $listed,
            outputRetention: $retention,
            definitions: $definitions === null || $definitions === [] ? null : array_map(static fn (mixed $definition) => self::toolDefinition($name, $definition), $definitions),
        );
    }

    private static function toolDefinition(string $group, mixed $definition): ToolDefinition
    {
        if (!$definition instanceof \stdClass) {
            throw new ConfigurationException("tool group \"{$group}\": a tool definition is a mapping with a name and a description");
        }
        $fields = self::fields($definition, self::TOOL_DEFINITION_KEYS, 'tool definition');
        $name = $fields['name'] ?? null;
        if ($name === null || $name === '' || !is_scalar($name)) {
            throw new ConfigurationException("tool group \"{$group}\": a tool definition needs a name");
        }
        $name = self::shown($name);
        $description = self::text($fields, 'description', $name, 'description');
        $title = self::text($fields, 'display_title', $name, 'display_title');
        $parameters = $fields['parameters'] ?? null;
        if ($parameters !== null && $parameters !== '' && !$parameters instanceof \stdClass) {
            throw new ConfigurationException("tool definition \"{$name}\": parameters must be a JSON Schema object, such as {type: object}");
        }
        $approval = $fields['approval'] ?? null;
        if ($approval !== null && $approval !== '' && !$approval instanceof \stdClass) {
            throw new ConfigurationException("tool definition \"{$name}\": approval must be a mapping with a title");
        }
        // A nested mapping stays an object.
        // Thus an empty nested mapping is sent as {}.
        /** @var ?array<string, mixed> $schema */
        $schema = $parameters instanceof \stdClass ? get_object_vars($parameters) : null;
        $approvalFields = $approval instanceof \stdClass ? self::fields($approval, self::TOOL_APPROVAL_KEYS, 'approval') : null;

        return new ToolDefinition(
            description: $description ?? '',
            name: $name,
            // The arguments are in the order of the checks.
            approval: $approvalFields === null ? null : new SessionToolApproval(
                title: self::text($approvalFields, 'title', $name, 'approval title') ?? '',
                message: self::text($approvalFields, 'message', $name, 'approval message'),
                reasonArgument: self::text($approvalFields, 'reason_argument', $name, 'approval reason_argument'),
                allowTitle: self::text($approvalFields, 'allow_title', $name, 'approval allow_title'),
                declineTitle: self::text($approvalFields, 'decline_title', $name, 'approval decline_title'),
            ),
            displayTitle: $title,
            parameters: $schema,
        );
    }

    /**
     * Returns the keys and values of a mapping. Refuses a key that is not in $keys. The refusal
     * gives the first unknown key in sort order. The label is the kind of mapping.
     *
     * @param list<string> $keys
     * @return array<mixed>
     */
    private static function fields(\stdClass $mapping, array $keys, string $label): array
    {
        $fields = get_object_vars($mapping);
        $unknown = array_values(array_diff(array_map(strval(...), array_keys($fields)), $keys));
        sort($unknown);
        if ($unknown !== []) {
            throw new ConfigurationException("unknown {$label} setting: {$unknown[0]}");
        }
        return $fields;
    }

    /**
     * Returns the text of a scalar in a tool definition. Returns null when the scalar is null or
     * empty. Refuses a list or a mapping. The label is the name of the setting in the refusal.
     *
     * @param array<mixed> $fields
     */
    private static function text(array $fields, string $key, string $definition, string $label): ?string
    {
        $value = $fields[$key] ?? null;
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_scalar($value)) {
            throw new ConfigurationException("tool definition \"{$definition}\": {$label} must be text");
        }
        return self::shown($value);
    }

    /**
     * Returns the text of a scalar as agent.yaml has it, for use in a refusal.
     */
    private static function shown(bool|int|float|string $value): string
    {
        return is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
    }

    /**
     * The model that controls the agent's floor and, optionally, `max_wait_ms`, as written: an
     * empty mapping is no choice again, which the router's default rules, and a key whose value is null is left
     * out. Only the shape is checked here; which models there are, and whether a wait names one,
     * is the router's to say.
     */
    private static function floorControl(mixed $value): ?FloorControl
    {
        if ($value === null) {
            return null;
        }
        if (!$value instanceof \stdClass) {
            throw new ConfigurationException('floor_control is a mapping of model and, optionally, max_wait_ms');
        }
        $model = null;
        $wait = null;
        foreach (get_object_vars($value) as $key => $each) {
            if ($key === 'model') {
                if (!is_string($each) && $each !== null) {
                    throw new ConfigurationException('floor_control.model must be a string');
                }
                $model = $each;
            } elseif ($key === 'max_wait_ms') {
                if (!is_int($each) && $each !== null) {
                    throw new ConfigurationException('floor_control.max_wait_ms must be an integer');
                }
                $wait = $each;
            } else {
                throw new ConfigurationException("\"{$key}\" is not a floor_control setting; model and max_wait_ms are");
            }
        }
        return new FloorControl(maxWaitMs: $wait, model: $model);
    }

    /**
     * Each setting is `enabled` or `disabled`, passed through for the router to judge.
     */
    private static function dispatch(mixed $value): ?AgentDispatch
    {
        if ($value === null) {
            return null;
        }
        if (!is_array($value) || (array_is_list($value) && $value !== [])) {
            throw new ConfigurationException('dispatch is a mapping');
        }
        $settings = ['incoming_call' => null, 'text' => null];
        foreach ($value as $key => $each) {
            if (!array_key_exists($key, $settings)) {
                throw new ConfigurationException("\"dispatch.{$key}\" is not something agent.yaml declares");
            }
            $setting = self::scalar("dispatch.{$key}", $each);
            $settings[$key] = $setting === '' ? null : (DispatchSetting::tryFrom($setting) ?? $setting);
        }
        return new AgentDispatch(incomingCall: $settings['incoming_call'], text: $settings['text']);
    }

    private static function sandboxOptions(mixed $value): ?SandboxOptions
    {
        if ($value === null) {
            return null;
        }
        if (!is_array($value) || (array_is_list($value) && $value !== [])) {
            throw new ConfigurationException('sandbox_options is a mapping');
        }
        $options = [];
        foreach ($value as $key => $each) {
            $name = "sandbox_options.{$key}";
            if (in_array($key, ['setup', 'allowed_domains', 'network_allow_list'], true)) {
                $options[$key] = self::strings($name, $each);
            } elseif (in_array($key, ['cpu', 'memory_gb', 'disk_gb'], true)) {
                if (!is_int($each) || $each < 0) {
                    throw new ConfigurationException("{$name} must be a whole number");
                }
                $options[$key] = $each;
            } elseif ($key === 'network') {
                if (!is_bool($each)) {
                    throw new ConfigurationException("{$name} must be true or false");
                }
                $options[$key] = $each;
            } elseif ($key === 'timeout') {
                try {
                    $seconds = Folder::deadline(self::scalar($name, $each));
                } catch (ConfigurationException) {
                    $seconds = 0.0;
                }
                if ($seconds <= 0 || $seconds > 30 * 60) {
                    throw new ConfigurationException("{$name} must be a duration up to 30m");
                }
                $options['timeout_ms'] = (int) round($seconds * 1000);
            } elseif ($key === 'image') {
                $options[$key] = self::scalar($name, $each);
            } else {
                throw new ConfigurationException("\"{$name}\" is not something agent.yaml declares");
            }
        }
        return SandboxOptions::fromArray($options);
    }

    /**
     * @param array<string, mixed> $values
     */
    private static function pick(array $values, string $key): string
    {
        return is_string($values[$key] ?? null) ? $values[$key] : '';
    }

    /**
     * @param array<string, mixed> $values
     * @return list<string>
     */
    private static function pickList(array $values, string $key): array
    {
        $list = $values[$key] ?? [];
        return is_array($list) ? array_values(array_filter($list, is_string(...))) : [];
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, string>
     */
    private static function pickTags(array $values): array
    {
        $tags = [];
        foreach (is_array($values['tags'] ?? null) ? $values['tags'] : [] as $name => $label) {
            if (is_string($label)) {
                $tags[(string) $name] = $label;
            }
        }
        return $tags;
    }
}
