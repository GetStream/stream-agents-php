<?php

declare(strict_types=1);

namespace GetStream\Agents\Tests\Unit;

use GetStream\Agents\Exception\ConfigurationException;
use GetStream\Agents\Folder;
use GetStream\Agents\Generated\GreetingMode;
use GetStream\Agents\Generated\ToolDefinition;
use GetStream\Agents\Generated\ToolGroup;
use GetStream\Agents\Json;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FolderTest extends TestCase
{
    private const string DEFINITIONS_OF = "name: jean\ntools:\n  - name: device\n    tools: [get_location]\n    definitions:";
    private const string ITEM = "\n      - ";

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/folder-' . bin2hex(random_bytes(6)) . '/jean';
        $this->write('agent.yaml', "name: jean\nllm: openai/gpt-5.6\n");
        $this->write('instructions.md', "You are Jean.\n");
        $this->write('skills/think.md', "---\ndescription: Work it out\ndeadline: 30s\n---\nReason it through.\n");
        $this->write('knowledge/pricing.md', "# Pricing\n\nA penny.\n");
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg(dirname($this->dir)));
    }

    public function testHashMatchesTheGoSdk(): void
    {
        self::assertSame('02a7b2c8428f31e3a2b93ca2f5a6ec70', Folder::load($this->dir)->hash());
    }

    public function testASkillFolderHashesTheWayGoDoes(): void
    {
        $this->write('agent.yaml', "name: jean\nllm: openai/gpt-5.6\nsandbox: daytona\n");
        $this->write('skills/pdf/SKILL.md', "---\ndescription: Fill PDF forms\ndeadline: 2m\n---\nFill the form.\n");
        $this->write('skills/pdf/reference/forms.md', "# Forms\n");
        $this->write('skills/pdf/scripts/fill.py', "print('filled')\n");
        $this->write('skills/pdf/scripts/lib/fill_lib.py', "def fill():\n    return 1\n");
        $this->write('skills/pdf/scripts/__pycache__/fill.cpython-313.pyc', "\xcb\x0d\xff");
        $this->write('skills/pdf/.DS_Store', "\x00\xff");

        $folder = Folder::load($this->dir);

        self::assertSame(['pdf', 'think'], array_map(static fn ($skill) => $skill->name, $folder->skills));
        self::assertSame(120.0, $folder->skills[0]->deadline);
        self::assertSame(
            ['reference/forms.md' => "# Forms\n", 'scripts/fill.py' => "print('filled')\n", 'scripts/lib/fill_lib.py' => "def fill():\n    return 1\n"],
            $folder->skills[0]->files,
        );
        self::assertSame([], $folder->skills[1]->files);
        self::assertSame('e47f7807b97bbcbdee683c6c481d1d36', $folder->hash());
    }

    public function testMovingASkillIntoAFolderKeepsTheHashAndAFileChangesIt(): void
    {
        $before = Folder::load($this->dir)->hash();
        $this->write('skills/think/SKILL.md', (string) file_get_contents($this->dir . '/skills/think.md'));
        unlink($this->dir . '/skills/think.md');

        self::assertSame($before, Folder::load($this->dir)->hash());

        $this->write('skills/think/notes.md', "Check twice.\n");

        self::assertNotSame($before, Folder::load($this->dir)->hash());
    }

    public function testASkillFolderNeedsSkillMd(): void
    {
        $this->write('skills/pdf/reference/forms.md', "# Forms\n");

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('skills/pdf has no SKILL.md, so it is not a skill');
        Folder::load($this->dir);
    }

    public function testASkillIsEitherAFileOrAFolder(): void
    {
        $this->write('skills/think/SKILL.md', "---\ndescription: Work it out\n---\nReason it through.\n");

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('skill "think" is both think and think.md');
        Folder::load($this->dir);
    }

    public function testASkillBringsOnlyTextFiles(): void
    {
        $this->write('skills/pdf/SKILL.md', "---\ndescription: Fill PDF forms\n---\nFill the form.\n");
        $this->write('skills/pdf/logo.png', "\x89PNG\xff");

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('logo.png is not text, and a skill brings only text files');
        Folder::load($this->dir);
    }

    public function testAKnowledgeUrlChangesTheHash(): void
    {
        $this->write('knowledge/urls.yaml', "- https://example.com/plans\n");
        $folder = Folder::load($this->dir);

        self::assertNotSame('02a7b2c8428f31e3a2b93ca2f5a6ec70', $folder->hash());
        self::assertSame('https://example.com/plans', $folder->knowledgeUrls[0]->url);
        self::assertCount(1, $folder->knowledge, 'urls.yaml is a declaration, not a document');
    }

    public function testARefreshScheduleHashesTheWayGoDoes(): void
    {
        $this->write('knowledge/urls.yaml', "- url: https://example.com/plans\n  refresh_hours: 24\n");

        $folder = Folder::load($this->dir);

        self::assertSame(24, $folder->knowledgeUrls[0]->refreshHours);
        self::assertSame('eb700759324810e0cf80e9ecdc7e3d4a', $folder->hash());
    }

    public function testSimulationsHashTheWayGoDoes(): void
    {
        $this->write('knowledge/urls.yaml', "- url: https://example.com/plans\n  refresh_hours: 24\n");
        $this->write('simulations/lunch.yaml', <<<'YAML'
            - name: lunch <&> order
              scenario: "Order a turkey club, then swap it for a veggie wrap/ café."
              assertion: The final order is one veggie wrap.
              variations: 3
              tags:
                team: b
                env: a
            - name: dinner
              scenario: Order soup.
              assertion: One soup.
              mode: audio

            YAML);

        $folder = Folder::load($this->dir);

        self::assertSame(['lunch <&> order', 'dinner'], array_map(static fn ($simulation) => $simulation->name, $folder->simulations ?? []));
        self::assertSame('c3bba1b0ab05b6408805ba25511ffbf7', $folder->hash());
    }

    public function testAnEmptySimulationsDirectoryIsAnEmptyListAndHashesTheWayGoDoes(): void
    {
        mkdir($this->dir . '/simulations');

        $folder = Folder::load($this->dir);

        self::assertSame([], $folder->simulations);
        self::assertSame('06272dda88821ce516e631787b335205', $folder->hash());
    }

    public function testNoSimulationsDirectoryIsNull(): void
    {
        self::assertNull(Folder::load($this->dir)->simulations);
    }

    public function testReadsGreetingSubagentAndHarness(): void
    {
        $this->write('agent.yaml', "greeting:\n  text: Hello there.\n  mode: exact\nsubagent: openai/gpt-5.6\nharness: default\n");

        $settings = Folder::load($this->dir)->settings;

        self::assertSame('Hello there.', $settings->greeting?->text);
        self::assertSame(GreetingMode::Exact, $settings->greeting->mode);
        self::assertSame('openai/gpt-5.6', $settings->subagent);
        self::assertSame('default', $settings->harness);
    }

    public function testAGreetingAsTextHasModeVariation(): void
    {
        $this->write('agent.yaml', "greeting: Hello there.\n");

        $greeting = Folder::load($this->dir)->settings->greeting;

        self::assertSame(['Hello there.', GreetingMode::Variation], [$greeting?->text, $greeting?->mode]);
    }

    public function testAnEmptyGreetingHasEmptyText(): void
    {
        $this->write('agent.yaml', "greeting: \"\"\n");

        $greeting = Folder::load($this->dir)->settings->greeting;

        self::assertSame(['', GreetingMode::Variation], [$greeting?->text, $greeting?->mode]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function greetingsWithoutMode(): iterable
    {
        yield 'no mode' => ["greeting:\n  text: Hello there.\n"];
        yield 'empty mode' => ["greeting:\n  text: Hello there.\n  mode: \"\"\n"];
    }

    #[DataProvider('greetingsWithoutMode')]
    public function testAGreetingWithoutModeHasModeVariation(string $contents): void
    {
        $this->write('agent.yaml', $contents);

        $greeting = Folder::load($this->dir)->settings->greeting;

        self::assertSame(['Hello there.', GreetingMode::Variation], [$greeting?->text, $greeting?->mode]);
    }

    public function testAGreetingWithNoValueIsNull(): void
    {
        $this->write('agent.yaml', "greeting:\n");

        self::assertNull(Folder::load($this->dir)->settings->greeting);
    }

    public function testRefusesAGreetingThatIsNotTextOrAMapping(): void
    {
        $this->write('agent.yaml', "greeting: [Hello there.]\n");

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('greeting must be a string, or a mapping with the keys "text" and "mode"');
        Folder::load($this->dir);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function refusedFiles(): iterable
    {
        yield 'refresh_hours of zero' => ['knowledge/urls.yaml', "- url: https://example.com/plans\n  refresh_hours: 0\n"];
        yield 'refresh_hours not a whole number' => ['knowledge/urls.yaml', "- url: https://example.com/plans\n  refresh_hours: 1.5\n"];
        yield 'unknown page key' => ['knowledge/urls.yaml', "- url: https://example.com/plans\n  refresh: 24\n"];
        yield 'unknown simulation key' => ['simulations/a.yaml', "- name: a\n  scenario: s\n  assertion: x\n  turns: 3\n"];
        yield 'simulation without an assertion' => ['simulations/a.yaml', "- name: a\n  scenario: s\n"];
        yield 'simulation in an unknown mode' => ['simulations/a.yaml', "- name: a\n  scenario: s\n  assertion: x\n  mode: video\n"];
        yield 'simulations file not a list' => ['simulations/a.yaml', "name: a\n"];
        yield 'speed, which is gone' => ['agent.yaml', "speed: 1.1\n"];
        yield 'unknown greeting key' => ['agent.yaml', "greeting:\n  text: Hello there.\n  voice: ash\n"];
    }

    #[DataProvider('refusedFiles')]
    public function testRefusesWhatGoRefusesInTheRestOfTheDirectory(string $file, string $contents): void
    {
        $this->write($file, $contents);

        $this->expectException(ConfigurationException::class);
        Folder::load($this->dir);
    }

    public function testASimulationNameIsUniqueAcrossFiles(): void
    {
        $this->write('simulations/a.yaml', "- name: lunch\n  scenario: s\n  assertion: x\n");
        $this->write('simulations/b.yml', "- name: lunch\n  scenario: s\n  assertion: x\n");

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('also declared in a.yaml');
        Folder::load($this->dir);
    }

    public function testReadsTheDirectory(): void
    {
        $folder = Folder::load($this->dir);

        self::assertSame('jean', $folder->name);
        self::assertSame('openai/gpt-5.6', $folder->settings->llm);
        self::assertSame('You are Jean.', $folder->instructions);
        self::assertSame('think', $folder->skills[0]->name);
        self::assertSame('Work it out', $folder->skills[0]->description);
        self::assertSame('Reason it through.', $folder->skills[0]->instructions);
        self::assertSame(30.0, $folder->skills[0]->deadline);
        self::assertSame('pricing.md', $folder->knowledge[0]->source);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refused(): iterable
    {
        yield 'misspelt key' => ["name: jean\nlmm: openai/gpt-5.6\n"];
        yield 'too many frames' => ["video:\n  max_frames: 9\n"];
        yield 'keyterms not a list' => ["keyterms: Stream Agents\n"];
        yield 'unknown dispatch key' => ["dispatch:\n  outgoing_call: enabled\n"];
        yield 'unknown sandbox_options key' => ["sandbox_options:\n  memory: 4\n"];
        yield 'sandbox timeout past 30m' => ["sandbox_options:\n  timeout: 2h\n"];
        yield 'sandbox size that is not a number' => ["sandbox_options:\n  cpu: two\n"];
        yield 'sandbox network that is not a boolean' => ["sandbox_options:\n  network: maybe\n"];
    }

    public function testReadsDispatchAsWritten(): void
    {
        $this->write('agent.yaml', "dispatch:\n  incoming_call: enabled\n  text: disabled\n");

        $dispatch = Folder::load($this->dir)->settings->dispatch;

        self::assertSame(['incoming_call' => 'enabled', 'text' => 'disabled'], $dispatch?->toArray());
    }

    #[DataProvider('refused')]
    public function testRefusesWhatGoRefuses(string $declaration): void
    {
        $this->write('agent.yaml', $declaration);

        $this->expectException(ConfigurationException::class);
        Folder::load($this->dir);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function refusedConnectors(): iterable
    {
        yield 'null entry' => ["connectors:\n  - \n", 'a connector needs a name'];
        yield 'empty name' => ["connectors:\n  - name: ''\n", 'a connector needs a name'];
        yield 'mapping without a name' => ["connectors:\n  - connector: linear\n", 'a connector needs a name'];
        yield 'empty tools' => ["connectors:\n  - name: linear\n    tools: []\n", 'connector "linear": tools: [] grants nothing; leave tools out for every tool'];
        yield 'connection as a map' => ["connectors:\n  - name: linear\n    connection:\n      id: conn_a\n", 'connector "linear": connection must be user, or an app connection\'s id or label'];
        yield 'empty connection' => ["connectors:\n  - name: linear\n    connection: ''\n", 'connector "linear": connection must be user, or an app connection\'s id or label'];
        yield 'unknown key' => ["connectors:\n  - name: linear\n    tool: [search]\n", '"connectors.tool" is not something agent.yaml declares'];
        yield 'not a list' => ["connectors: linear\n", 'connectors must be a list'];
    }

    /**
     * Every SDK refuses these rows with the same reasons.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function refusedToolGroups(): iterable
    {
        yield 'mapping' => ["tools:\n  progressive: true\n", 'tools is a list of groups, each with a name and its tools, such as - {name: booking, loading: full, tools: [lookup_booking]}; progressive: true is now loading: summary, and output_retention moves onto each group'];
        yield 'empty mapping' => ["tools: {}\n", 'tools is a list of groups, each with a name and its tools, such as - {name: booking, loading: full, tools: [lookup_booking]}; progressive: true is now loading: summary, and output_retention moves onto each group'];
        yield 'scalar' => ["tools: lookup_order\n", 'tools must be a list of groups'];
        yield 'item scalar' => ["tools:\n  - lookup_order\n", 'a tool group is a mapping with a name and its tools'];
        yield 'item null' => ["tools:\n  - ~\n", 'a tool group is a mapping with a name and its tools'];
        yield 'unknown key' => ["tools:\n  - name: orders\n    tools: [a]\n    foo: 1\n", 'unknown tool group setting: foo'];
        yield 'no name' => ["tools:\n  - tools: [a]\n", 'a tool group needs a name'];
        yield 'upper-case name' => ["tools:\n  - name: Orders\n    tools: [a]\n", 'tool group "Orders": name is a lowercase letter, then up to 62 lowercase letters, digits, - or _'];
        yield 'number name' => ["tools:\n  - name: 7\n    tools: [a]\n", 'tool group "7": name is a lowercase letter, then up to 62 lowercase letters, digits, - or _'];
        yield 'mapping name' => ["tools:\n  - name: {a: b}\n    tools: [a]\n", 'a tool group name is a lowercase letter, then up to 62 lowercase letters, digits, - or _'];
        yield 'no tools' => ["tools:\n  - name: orders\n", 'tool group "orders" names no tools'];
        yield 'empty tools' => ["tools:\n  - name: orders\n    tools: []\n", 'tool group "orders" names no tools'];
        yield 'scalar tools' => ["tools:\n  - name: orders\n    tools: a\n", 'tool group "orders" names no tools'];
        yield 'mapping tool' => ["tools:\n  - name: orders\n    tools: [{a: b}]\n", 'tool group "orders" should name its tools as text'];
        yield 'number tool' => ["tools:\n  - name: orders\n    tools: [1]\n", 'tool group "orders" should name its tools as text'];
        yield 'null tool' => ["tools:\n  - name: orders\n    tools: [~]\n", 'tool group "orders" should name its tools as text'];
        yield 'unknown loading' => ["tools:\n  - name: orders\n    loading: eager\n    tools: [a]\n", 'tool group "orders": loading is full, summary, deferred, not "eager"'];
        yield 'retention without a unit' => ["tools:\n  - name: orders\n    output_retention: 30\n    tools: [a]\n", 'tool group "orders": output_retention is none, a number of hours such as 12h, or a number of days such as 30d, not "30"'];
        yield 'retention in minutes' => ["tools:\n  - name: orders\n    output_retention: 30m\n    tools: [a]\n", 'tool group "orders": output_retention is none, a number of hours such as 12h, or a number of days such as 30d, not "30m"'];
        yield 'retention of zero' => ["tools:\n  - name: orders\n    output_retention: 0h\n    tools: [a]\n", 'tool group "orders": output_retention is none, a number of hours such as 12h, or a number of days such as 30d, not "0h"'];
        yield 'retention as a list' => ["tools:\n  - name: orders\n    output_retention: [a]\n    tools: [a]\n", 'tool group "orders": output_retention is none, a number of hours such as 12h, or a number of days such as 30d'];
    }

    #[DataProvider('refusedToolGroups')]
    public function testRefusesAToolGroupItCannotReadWithItsReason(string $declaration, string $reason): void
    {
        $this->write('agent.yaml', "name: jean\n" . $declaration);

        try {
            Folder::load($this->dir);
            self::fail('the tool group was read');
        } catch (ConfigurationException $refused) {
            self::assertStringEndsWith("agent.yaml: {$reason}", $refused->getMessage());
        }
    }

    public function testReadsToolGroupsAndLeavesOutAnEmptySetting(): void
    {
        $this->write('agent.yaml', "name: jean\ntools:\n  - name: orders\n    tools: [lookup_order]\n"
            . "  - name: billing\n    loading: summary\n    output_retention: 30d\n    tools: [refund, invoice]\n"
            . "  - name: notes\n    loading: ~\n    output_retention: ~\n    tools: [a]\n");

        $tools = Folder::load($this->dir)->settings->tools ?? [];

        self::assertSame([
            ['name' => 'orders', 'tools' => ['lookup_order']],
            ['name' => 'billing', 'tools' => ['refund', 'invoice'], 'loading' => 'summary', 'output_retention' => '30d'],
            ['name' => 'notes', 'tools' => ['a']],
        ], array_map(static fn (ToolGroup $group) => $group->toArray(), $tools));
    }

    /**
     * The router checks the range of output_retention. The SDK checks only its form.
     */
    public function testLoadsAnOutputRetentionOfTheRightForm(): void
    {
        foreach (['none', '3651d'] as $retention) {
            $this->write('agent.yaml', "name: jean\ntools:\n  - name: orders\n    output_retention: {$retention}\n    tools: [a]\n");

            self::assertSame($retention, (Folder::load($this->dir)->settings->tools ?? [])[0]->outputRetention ?? null);
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function valuesThatEndInANewLine(): iterable
    {
        yield 'name' => ["name: \"orders\\n\"\n    tools: [a]\n", "tool group \"orders\n\": name is a lowercase letter, then up to 62 lowercase letters, digits, - or _"];
        yield 'output_retention' => ["name: orders\n    output_retention: \"30d\\n\"\n    tools: [a]\n", "tool group \"orders\": output_retention is none, a number of hours such as 12h, or a number of days such as 30d, not \"30d\n\""];
    }

    #[DataProvider('valuesThatEndInANewLine')]
    public function testRefusesAValueThatEndsInANewLine(string $group, string $reason): void
    {
        $this->write('agent.yaml', "name: jean\ntools:\n  - " . $group);

        try {
            Folder::load($this->dir);
            self::fail('the tool group was read');
        } catch (ConfigurationException $refused) {
            self::assertStringEndsWith("agent.yaml: {$reason}", $refused->getMessage());
        }
    }

    /**
     * Every SDK refuses the rows up to "list approval title" with the same reasons.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function refusedToolDefinitions(): iterable
    {
        yield 'scalar' => [' get_location', 'tool group "device": definitions must be a list, one mapping for each function'];
        yield 'mapping' => [' {name: get_location}', 'tool group "device": definitions must be a list, one mapping for each function'];
        yield 'item scalar' => [self::ITEM . 'get_location', 'tool group "device": a tool definition is a mapping with a name and a description'];
        yield 'item null' => [self::ITEM . '~', 'tool group "device": a tool definition is a mapping with a name and a description'];
        yield 'unknown key' => [self::ITEM . '{name: get_location, summary: Where.}', 'unknown tool definition setting: summary'];
        yield 'two unknown keys' => [self::ITEM . '{name: get_location, zeta: 1, beta: 2}', 'unknown tool definition setting: beta'];
        yield 'no name' => [self::ITEM . '{description: Where.}', 'tool group "device": a tool definition needs a name'];
        yield 'empty name' => [self::ITEM . '{name: "", description: Where.}', 'tool group "device": a tool definition needs a name'];
        yield 'null name' => [self::ITEM . '{name: ~, description: Where.}', 'tool group "device": a tool definition needs a name'];
        yield 'list name' => [self::ITEM . '{name: [a], description: Where.}', 'tool group "device": a tool definition needs a name'];
        yield 'list description' => [self::ITEM . '{name: get_location, description: [a]}', 'tool definition "get_location": description must be text'];
        yield 'mapping display_title' => [self::ITEM . '{name: get_location, display_title: {a: b}}', 'tool definition "get_location": display_title must be text'];
        yield 'scalar parameters' => [self::ITEM . '{name: get_location, parameters: object}', 'tool definition "get_location": parameters must be a JSON Schema object, such as {type: object}'];
        yield 'list parameters' => [self::ITEM . '{name: get_location, parameters: [a]}', 'tool definition "get_location": parameters must be a JSON Schema object, such as {type: object}'];
        yield 'scalar approval' => [self::ITEM . '{name: get_location, approval: Share it}', 'tool definition "get_location": approval must be a mapping with a title'];
        yield 'unknown approval key' => [self::ITEM . '{name: get_location, approval: {title: Share it, button: Yes}}', 'unknown approval setting: button'];
        yield 'list approval title' => [self::ITEM . '{name: get_location, approval: {title: [a]}}', 'tool definition "get_location": approval title must be text'];
        yield 'mapping approval title' => [self::ITEM . '{name: get_location, approval: {title: {a: b}}}', 'tool definition "get_location": approval title must be text'];
        foreach (['message', 'reason_argument', 'allow_title', 'decline_title'] as $key) {
            yield "list approval {$key}" => [self::ITEM . "{name: get_location, approval: {title: Share it, {$key}: [a]}}", "tool definition \"get_location\": approval {$key} must be text"];
            yield "mapping approval {$key}" => [self::ITEM . "{name: get_location, approval: {title: Share it, {$key}: {a: b}}}", "tool definition \"get_location\": approval {$key} must be text"];
        }
    }

    #[DataProvider('refusedToolDefinitions')]
    public function testRefusesAToolDefinitionItCannotReadWithItsReason(string $definitions, string $reason): void
    {
        $this->write('agent.yaml', self::DEFINITIONS_OF . $definitions . "\n");

        try {
            Folder::load($this->dir);
            self::fail('the tool definition was read');
        } catch (ConfigurationException $refused) {
            self::assertStringEndsWith("agent.yaml: {$reason}", $refused->getMessage());
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function emptyDefinitions(): iterable
    {
        yield 'empty list' => [' []'];
        yield 'null' => [' ~'];
        yield 'no value' => [''];
        yield 'empty text' => [' ""'];
    }

    #[DataProvider('emptyDefinitions')]
    public function testLeavesOutAnEmptyDefinitionsList(string $definitions): void
    {
        $this->write('agent.yaml', self::DEFINITIONS_OF . $definitions . "\n");

        $tools = Folder::load($this->dir)->settings->tools ?? [];

        self::assertCount(1, $tools);
        self::assertNull($tools[0]->definitions);
    }

    public function testReadsToolDefinitionTextsAsWritten(): void
    {
        $this->write('agent.yaml', self::DEFINITIONS_OF . self::ITEM . "name: get_location\n        description: Where the person is.\n        display_title: Checking your location\n"
            . '        approval: {title: Share your location?, message: Only your city., reason_argument: purpose, allow_title: Share, decline_title: Not now}'
            . self::ITEM . "{name: 7, description: 42}\n");

        self::assertSame([
            ['description' => 'Where the person is.', 'name' => 'get_location',
                'approval' => ['title' => 'Share your location?', 'allow_title' => 'Share', 'decline_title' => 'Not now', 'message' => 'Only your city.', 'reason_argument' => 'purpose'],
                'display_title' => 'Checking your location'],
            ['description' => '42', 'name' => '7'],
        ], array_map(static fn (ToolDefinition $definition) => $definition->toArray(), $this->definitions()));
    }

    /**
     * The generated types always write description and approval.title. Thus a definition without
     * them sends empty text. Go does the same. The router refuses both values.
     */
    public function testLeavesOutAToolDefinitionSettingWithNoValue(): void
    {
        $this->write('agent.yaml', self::DEFINITIONS_OF . self::ITEM . "name: get_location\n        description: \"\"\n        display_title: ~\n        parameters:\n        approval:"
            . self::ITEM . '{name: list_events, parameters: "", approval: ""}'
            . self::ITEM . "{name: find, approval: {}}\n");

        self::assertSame([
            ['description' => '', 'name' => 'get_location'],
            ['description' => '', 'name' => 'list_events'],
            ['description' => '', 'name' => 'find', 'approval' => ['title' => '']],
        ], array_map(static fn (ToolDefinition $definition) => $definition->toArray(), $this->definitions()));
    }

    public function testToolDefinitionParametersHaveTheirYamlTypes(): void
    {
        $this->write('agent.yaml', self::DEFINITIONS_OF . self::ITEM . "name: get_location\n        parameters:\n"
            . "          n: ~\n          e:\n          b1: true\n          b2: FALSE\n          i: 42\n          neg: -3\n          o: 0o17\n          h: 0x1F\n"
            . "          f: 1.5\n          x: 1e3\n          d: .5\n          s1: \"7\"\n          s2: !!str true\n          s3: yes\n          s4: on\n          s5: 0xwallet\n"
            . "          list: [1, a, true]\n          nested: {k: v}\n          emp: {}\n          7: seven\n");

        $definitions = $this->definitions();
        self::assertCount(1, $definitions);
        $parameters = $definitions[0]->parameters ?? [];

        self::assertEquals(
            json_decode('{"n":null,"e":null,"b1":true,"b2":false,"i":42,"neg":-3,"o":15,"h":31,"f":1.5,"x":1000,"d":0.5,"s1":"7","s2":"true","s3":"yes","s4":"on","s5":"0xwallet","list":[1,"a",true],"nested":{"k":"v"},"emp":{},"7":"seven"}'),
            json_decode(Json::encode($definitions[0]->toArray()['parameters'] ?? null)),
        );
        self::assertSame(42, $parameters['i']);
        self::assertSame(15, $parameters['o']);
        self::assertSame(31, $parameters['h']);
        self::assertSame(1.5, $parameters['f']);
        self::assertTrue($parameters['b1']);
        self::assertSame('7', $parameters['s1']);
        self::assertSame('true', $parameters['s2']);
        self::assertNull($parameters['n']);
    }

    public function testLoadsToolDefinitionsThatUseAnAlias(): void
    {
        $this->write('agent.yaml', self::DEFINITIONS_OF
            . self::ITEM . "name: get_location\n        description: &d Where.\n        parameters: &p {type: object, required: [purpose]}\n        approval: &a {title: Share?}"
            . self::ITEM . "name: list_events\n        description: *d\n        parameters: *p\n        approval: *a\n");

        $definitions = $this->definitions();

        self::assertCount(2, $definitions);
        self::assertEquals(
            json_decode('{"name":"list_events","description":"Where.","parameters":{"type":"object","required":["purpose"]},"approval":{"title":"Share?"}}'),
            json_decode(Json::encode($definitions[1]->toArray())),
        );
    }

    #[DataProvider('refusedConnectors')]
    public function testRefusesConnectorsTheWayGoDoes(string $declaration, string $message): void
    {
        $this->write('agent.yaml', $declaration);

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage($message);
        Folder::load($this->dir);
    }

    /**
     * end_of_turn is gone: its one knob is floor_control's max_wait_ms.
     */
    public function testRefusesAnEndOfTurn(): void
    {
        $this->write('agent.yaml', "end_of_turn:\n  max_wait_ms: 900\n");

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('"end_of_turn" is not something agent.yaml declares');
        Folder::load($this->dir);
    }

    /**
     * @return iterable<string, array{string, ?array<string, mixed>}>
     */
    public static function floorControls(): iterable
    {
        yield 'model and wait' => ["floor_control:\n  model: stream/chorus-asr\n  max_wait_ms: 800\n", ['max_wait_ms' => 800, 'model' => 'stream/chorus-asr']];
        yield 'model alone' => ["floor_control: {model: stream/chorus-asr}\n", ['model' => 'stream/chorus-asr']];
        yield 'a null wait' => ["floor_control:\n  model: stream/chorus-asr\n  max_wait_ms: ~\n", ['model' => 'stream/chorus-asr']];
        yield 'a wait for the router to judge' => ["floor_control: {max_wait_ms: 800}\n", ['max_wait_ms' => 800]];
        yield 'empty, no choice again' => ["floor_control: {}\n", []];
        yield 'no value' => ["floor_control:\n", null];
        yield 'null' => ["floor_control: ~\n", null];
        yield 'left out' => ["llm: openai/gpt-5.6\n", null];
    }

    /**
     * floor_control is read as written; which models there are is the router's to say.
     *
     * @param ?array<string, mixed> $chosen
     */
    #[DataProvider('floorControls')]
    public function testReadsFloorControlAsWritten(string $declaration, ?array $chosen): void
    {
        $this->write('agent.yaml', $declaration);

        self::assertSame($chosen, Folder::load($this->dir)->settings->floorControl?->toArray());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function refusedFloorControls(): iterable
    {
        $mapping = 'floor_control is a mapping of model and, optionally, max_wait_ms';
        yield 'the string it once was' => ["floor_control: stream/chorus-asr\n", $mapping];
        yield 'a list' => ["floor_control: [stream/chorus-asr]\n", $mapping];
        yield 'an empty list' => ["floor_control: []\n", $mapping];
        yield 'a boolean' => ["floor_control: true\n", $mapping];
        yield 'a number' => ["floor_control: 1\n", $mapping];
        yield 'an unknown key' => ["floor_control:\n  model: stream/chorus-asr\n  mode: act\n", '"mode" is not a floor_control setting; model and max_wait_ms are'];
        yield 'a model that is not a string' => ["floor_control:\n  model: 1\n", 'floor_control.model must be a string'];
        yield 'a wait that is not a number' => ["floor_control:\n  model: stream/chorus-asr\n  max_wait_ms: soon\n", 'floor_control.max_wait_ms must be an integer'];
        yield 'a fractional wait' => ["floor_control:\n  model: stream/chorus-asr\n  max_wait_ms: 800.5\n", 'floor_control.max_wait_ms must be an integer'];
    }

    #[DataProvider('refusedFloorControls')]
    public function testRefusesAFloorControlThatCannotBeRead(string $declaration, string $message): void
    {
        $this->write('agent.yaml', $declaration);

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage($message);
        Folder::load($this->dir);
    }

    public function testReadsConnectorsAsWritten(): void
    {
        $this->write('agent.yaml', "connectors:\n  - linear\n  - name: issues\n    connector: linear\n    tools: [search]\n    connection: prod\n    required: false\n");

        $connectors = Folder::load($this->dir)->settings->connectors;

        self::assertSame(['linear', 'issues'], array_map(static fn ($each) => $each->name, $connectors ?? []));
        self::assertSame([null, ['search']], array_map(static fn ($each) => $each->tools, $connectors ?? []));
        self::assertSame(['', 'linear'], array_map(static fn ($each) => $each->connector, $connectors ?? []));
        self::assertSame([null, 'prod'], array_map(static fn ($each) => $each->connection, $connectors ?? []));
        self::assertSame([null, false], array_map(static fn ($each) => $each->required, $connectors ?? []));
    }

    public function testConnectorsLeftOutAreNullAndAnEmptyListIsEmpty(): void
    {
        self::assertNull(Folder::load($this->dir)->settings->connectors);

        $this->write('agent.yaml', "connectors: []\n");

        self::assertSame([], Folder::load($this->dir)->settings->connectors);
    }

    public function testConnectorsAreHashedAsWritten(): void
    {
        $before = Folder::load($this->dir)->hash();
        $this->write('agent.yaml', "name: jean\nllm: openai/gpt-5.6\nconnectors: [linear]\n");

        self::assertNotSame($before, Folder::load($this->dir)->hash());
    }

    /**
     * @return iterable<string, array{string, ?list<array<string, mixed>>}>
     */
    public static function declaredAgents(): iterable
    {
        yield 'full and minimal' => [
            "agents:\n  - config: billing\n    tool: ask_billing\n    description: Answers questions about invoices.\n    timeout_ms: 60000\n    max_tool_rounds: -1\n  - {config: returns, tool: ask_returns}\n",
            [
                ['config' => 'billing', 'tool' => 'ask_billing', 'description' => 'Answers questions about invoices.', 'timeout_ms' => 60000, 'max_tool_rounds' => -1],
                ['config' => 'returns', 'tool' => 'ask_returns'],
            ],
        ];
        yield 'inline zero rounds' => [
            "agents: [{config: billing, tool: ask_billing, max_tool_rounds: 0}]\n",
            [['config' => 'billing', 'tool' => 'ask_billing', 'max_tool_rounds' => 0]],
        ];
        yield 'zero timeout kept for router' => [
            "agents:\n  - config: billing\n    tool: ask_billing\n    timeout_ms: 0\n",
            [['config' => 'billing', 'tool' => 'ask_billing', 'timeout_ms' => 0]],
        ];
        yield 'null and empty optional fields omitted' => [
            "agents:\n  - config: billing\n    tool: ask_billing\n    description:\n    timeout_ms: ~\n    max_tool_rounds: null\n  - {config: returns, tool: ask_returns, description: ''}\n",
            [
                ['config' => 'billing', 'tool' => 'ask_billing'],
                ['config' => 'returns', 'tool' => 'ask_returns'],
            ],
        ];
        yield 'empty list clears' => ["agents: []\n", []];
        yield 'no value keeps' => ["agents:\nllm: llm-fast\n", null];
        yield 'null keeps' => ["agents: null\n", null];
        yield 'comment only keeps' => ["agents:\n  # later\n", null];
        yield 'absent keeps' => ["llm: llm-fast\n", null];
    }

    /**
     * @param ?list<array<string, mixed>> $expected
     */
    #[DataProvider('declaredAgents')]
    public function testReadsAgentsAsWritten(string $declaration, ?array $expected): void
    {
        $this->write('agent.yaml', "name: jean\n" . $declaration);

        $agents = Folder::load($this->dir)->settings->agents;

        self::assertSame(
            $expected,
            $agents === null ? null : array_map(static fn ($agent): array => $agent->toArray(), $agents),
        );
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function refusedAgents(): iterable
    {
        yield 'scalar' => ["agents: billing\n", 'agents should be a list'];
        yield 'mapping' => ["agents:\n  config: billing\n", 'agents should be a list'];
        yield 'empty mapping' => ["agents: {}\n", 'agents should be a list'];
        yield 'boolean' => ["agents: true\n", 'agents should be a list'];
        yield 'scalar item' => ["agents:\n  - billing\n", 'agents: each one is a mapping with a config and a tool'];
        yield 'null item' => ["agents:\n  - ~\n", 'agents: each one is a mapping with a config and a tool'];
        yield 'list item' => ["agents:\n  - [billing]\n", 'agents: each one is a mapping with a config and a tool'];
        yield 'missing config' => ["agents:\n  - tool: ask_billing\n", 'agents: each one is a mapping with a config and a tool'];
        yield 'missing tool' => ["agents:\n  - config: billing\n", 'agents: each one is a mapping with a config and a tool'];
        yield 'empty config' => ["agents:\n  - config: ''\n    tool: ask_billing\n", 'agents: each one is a mapping with a config and a tool'];
        yield 'empty tool' => ["agents:\n  - config: billing\n    tool: ''\n", 'agents: each one is a mapping with a config and a tool'];
        yield 'unknown key' => ["agents:\n  - config: billing\n    tool: ask_billing\n    timeout: 60000\n", 'unknown agents setting: timeout'];
        yield 'non-string config' => ["agents:\n  - config: 123\n    tool: ask_billing\n", 'agents.config must be a string'];
        yield 'non-string tool' => ["agents:\n  - config: billing\n    tool: true\n", 'agents.tool must be a string'];
        yield 'non-string description' => ["agents:\n  - config: billing\n    tool: ask_billing\n    description: 42\n", 'agents.description must be a string'];
        yield 'list description' => ["agents:\n  - config: billing\n    tool: ask_billing\n    description: [a]\n", 'agents.description must be a string'];
        yield 'duration timeout_ms' => ["agents:\n  - config: billing\n    tool: ask_billing\n    timeout_ms: 1m\n", 'agents.timeout_ms must be an integer'];
        yield 'string timeout_ms' => ["agents:\n  - config: billing\n    tool: ask_billing\n    timeout_ms: '60000'\n", 'agents.timeout_ms must be an integer'];
        yield 'empty string timeout_ms' => ["agents:\n  - config: billing\n    tool: ask_billing\n    timeout_ms: ''\n", 'agents.timeout_ms must be an integer'];
        yield 'bool timeout_ms' => ["agents:\n  - config: billing\n    tool: ask_billing\n    timeout_ms: true\n", 'agents.timeout_ms must be an integer'];
        yield 'float max_tool_rounds' => ["agents:\n  - config: billing\n    tool: ask_billing\n    max_tool_rounds: 2.5\n", 'agents.max_tool_rounds must be an integer'];
        yield 'string max_tool_rounds' => ["agents:\n  - config: billing\n    tool: ask_billing\n    max_tool_rounds: four\n", 'agents.max_tool_rounds must be an integer'];
    }

    #[DataProvider('refusedAgents')]
    public function testRefusesAgentsThatCannotBeRead(string $declaration, string $message): void
    {
        $this->write('agent.yaml', "name: jean\n" . $declaration);

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage($message);
        Folder::load($this->dir);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function namedPlugins(): iterable
    {
        yield 'a list' => ["plugins: [sentry]\n"];
        yield 'a list beside connectors' => ["plugins: [linear]\nconnectors: [linear]\n"];
        yield 'a block list' => ["plugins:\n  - sentry\n"];
        yield 'a name' => ["plugins: sentry\n"];
        yield 'a mapping' => ["plugins:\n  sentry: {}\n"];
        yield 'an empty mapping' => ["plugins: {}\n"];
        yield 'a list of an empty name' => ["plugins: ['']\n"];
    }

    #[DataProvider('namedPlugins')]
    public function testRefusesPluginsAndPointsToConnectors(string $declaration): void
    {
        $this->write('agent.yaml', "name: jean\n" . $declaration);

        try {
            Folder::load($this->dir);
            self::fail('a folder that names plugins loaded');
        } catch (ConfigurationException $refused) {
            self::assertSame(
                $this->dir . '/agent.yaml: plugins is no longer read: plugins were replaced by connectors, so name the provider under connectors',
                $refused->getMessage(),
            );
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function emptyPlugins(): iterable
    {
        yield 'an empty list' => ["plugins: []\n"];
        yield 'no value' => ["plugins:\n"];
        yield 'null' => ["plugins: null\n"];
    }

    #[DataProvider('emptyPlugins')]
    public function testAnEmptyPluginsKeyStillLoads(string $declaration): void
    {
        $this->write('agent.yaml', "name: jean\nllm: openai/gpt-5.6\n" . $declaration);

        $settings = Folder::load($this->dir)->settings;

        self::assertSame('openai/gpt-5.6', $settings->llm);
        self::assertNull($settings->connectors);
    }

    public function testStampRoundTrips(): void
    {
        $folder = Folder::load($this->dir);
        self::assertSame('', $folder->stamp());

        $folder->writeStamp($folder->hash());

        self::assertSame($folder->hash(), $folder->stamp());
        $written = Json::asObject(Json::decode((string) file_get_contents($this->dir . '/.agent_sync')));
        self::assertSame(['hash', 'synced_at'], array_keys($written));
        self::assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\+00:00$/', Json::string($written, 'synced_at'));
    }

    public function testNeedsAgentYaml(): void
    {
        unlink($this->dir . '/agent.yaml');

        $this->expectException(ConfigurationException::class);
        Folder::load($this->dir);
    }

    /**
     * @return iterable<string, array{array<string, string>, array<string, string>, string, string}>
     */
    public static function linkedOut(): iterable
    {
        $skill = "---\ndescription: Work it out\n---\nReason it through.\n";
        yield 'agent.yaml' => [['agent.yaml' => "name: jean\n"], [], 'agent.yaml', 'agent.yaml'];
        yield 'instructions' => [['notes.md' => "Elsewhere.\n"], [], 'instructions.md', 'notes.md'];
        yield 'guardrail' => [['notes.md' => "Elsewhere.\n"], [], 'guardrail.md', 'notes.md'];
        yield 'skills directory' => [['skills/think.md' => $skill], [], 'skills', 'skills'];
        yield 'skill file' => [['think.md' => $skill], [], 'skills/think.md', 'think.md'];
        yield 'skill folder' => [['other/SKILL.md' => $skill], [], 'skills/other', 'other'];
        yield "skill folder's SKILL.md" => [['SKILL.md' => $skill], [], 'skills/other/SKILL.md', 'SKILL.md'];
        yield 'file in a skill folder' => [['notes.txt' => "Elsewhere.\n"], ['skills/other/SKILL.md' => $skill], 'skills/other/notes.txt', 'notes.txt'];
        yield 'folder in a skill folder' => [['reference/notes.txt' => "Elsewhere.\n"], ['skills/other/SKILL.md' => $skill], 'skills/other/reference', 'reference'];
        yield 'knowledge directory' => [['knowledge/doc.md' => "Elsewhere.\n"], [], 'knowledge', 'knowledge'];
        yield 'knowledge document' => [['doc.md' => "Elsewhere.\n"], [], 'knowledge/doc.md', 'doc.md'];
        yield 'knowledge pages' => [['urls.yaml' => "- https://example.com/elsewhere\n"], [], 'knowledge/urls.yaml', 'urls.yaml'];
        yield 'simulations directory' => [['simulations/calls.yaml' => "[]\n"], [], 'simulations', 'simulations'];
        yield 'simulation file' => [['calls.yaml' => "[]\n"], [], 'simulations/calls.yaml', 'calls.yaml'];
    }

    /**
     * @param array<string, string> $outside
     * @param array<string, string> $inside
     */
    #[DataProvider('linkedOut')]
    public function testAFileLinkedFromOutsideTheAgentDirectoryIsRefused(array $outside, array $inside, string $linked, string $to): void
    {
        $elsewhere = dirname($this->dir) . '/elsewhere';
        foreach ($outside as $name => $contents) {
            $this->write('../elsewhere/' . $name, $contents);
        }
        foreach ($inside as $name => $contents) {
            $this->write($name, $contents);
        }
        $this->link($linked, $elsewhere . '/' . $to);

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage("jean/{$linked} links outside the agent directory");
        Folder::load($this->dir);
    }

    public function testAKnowledgeDirectoryLinkedOneLevelUpIsRefused(): void
    {
        // Nothing else is up there, so only refusing knowledge/ itself stops a walk reading the
        // agent's own files back through it.
        $this->link('knowledge', dirname($this->dir));

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('jean/knowledge links outside the agent directory');
        Folder::load($this->dir);
    }

    public function testALinkThatStaysInsideTheAgentDirectoryIsRead(): void
    {
        $this->write('shared/notes.md', "Be brief.\n");
        $this->write('shared/pricing.md', "A penny.\n");
        $this->link('instructions.md', 'shared/notes.md');
        $this->write('shared/think.md', "---\ndescription: Work it out\n---\nReason it through.\n");
        $this->link('skills/think.md', '../shared/think.md');
        $this->link('knowledge/pricing.md', '../shared/pricing.md');
        // The agent directory is itself reached through a link, as a checkout often is.
        $through = dirname($this->dir) . '/linked';
        symlink($this->dir, $through);

        $folder = Folder::load($through);

        self::assertSame('Be brief.', $folder->instructions);
        self::assertSame(['Reason it through.'], array_map(static fn ($skill) => $skill->instructions, $folder->skills));
        self::assertSame([['pricing.md', "A penny.\n"]], array_map(static fn ($document) => [$document->source, $document->text], $folder->knowledge));
    }

    public function testAnAgentDirectoryNamedRelativeToTheWorkingDirectoryKeepsItsLinks(): void
    {
        $this->write('shared/pricing.md', "A penny.\n");
        $this->link('knowledge/pricing.md', $this->dir . '/shared/pricing.md');
        // Relative to the working directory, without changing it under the other tests.
        $relative = str_repeat('../', substr_count((string) getcwd(), '/')) . ltrim($this->dir, '/');

        self::assertSame(['pricing.md'], array_map(static fn ($document) => $document->source, Folder::load($relative)->knowledge));

        $this->write('../elsewhere/notes.md', "Elsewhere.\n");
        $this->link('instructions.md', dirname($this->dir) . '/elsewhere/notes.md');
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('instructions.md links outside the agent directory');
        Folder::load($relative);
    }

    public function testANameThatOnlySharesAPrefixIsComparedAsAWhole(): void
    {
        $this->write('..shared/a.md', "A penny.\n");
        $this->link('knowledge/pricing.md', '../..shared/a.md');

        self::assertSame("A penny.\n", Folder::load($this->dir)->knowledge[0]->text);

        $this->write('../jean-2/notes.md', "Elsewhere.\n");
        $this->link('instructions.md', $this->dir . '-2/notes.md');
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('instructions.md links outside the agent directory');
        Folder::load($this->dir);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function loops(): iterable
    {
        yield 'instructions' => ['instructions.md'];
        yield 'skill file' => ['skills/loop.md'];
        yield 'knowledge document' => ['knowledge/loop.md'];
        yield 'simulation file' => ['simulations/loop.yaml'];
    }

    #[DataProvider('loops')]
    public function testALinkToItselfIsRefused(string $linked): void
    {
        $this->link($linked, $this->dir . '/' . $linked);

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage("{$linked} links outside the agent directory");
        Folder::load($this->dir);
    }

    public function testHiddenFilesAreLeftOutOfKnowledge(): void
    {
        $this->write('knowledge/.draft.md', "Not yet.\n");
        $this->write('knowledge/.git/notes.md', "Not a document.\n");
        $this->write('knowledge/__pycache__/notes.md', "Not a document.\n");
        $this->write('knowledge/guides/setup.md', "Plug it in.\n");
        $this->write('knowledge/guides/.draft.md', "Not yet.\n");
        $this->write('knowledge/guides/.git/notes.md', "Not a document.\n");

        self::assertSame(['guides/setup.md', 'pricing.md'], array_map(static fn ($document) => $document->source, Folder::load($this->dir)->knowledge));
    }

    public function testAnEditorsLockFileInSkillsAndSimulationsIsLeftOut(): void
    {
        $this->write('skills/.draft.md', "---\ndescription: Not yet\n---\nLater.\n");
        $this->write('simulations/calls.yaml', "- name: lunch\n  scenario: Order lunch.\n  assertion: Lunch is ordered.\n");
        $this->write('simulations/.draft.yaml', "- name: draft\n  scenario: Order lunch.\n  assertion: Lunch is ordered.\n");
        // What Emacs leaves beside a file with unsaved edits: a link to who is editing it.
        $this->link('skills/.#think.md', 'jean@laptop.4242:1732500000');
        $this->link('simulations/.#calls.yaml', 'jean@laptop.4242:1732500000');

        $folder = Folder::load($this->dir);

        self::assertSame('You are Jean.', $folder->instructions);
        self::assertSame(['think'], array_map(static fn ($skill) => $skill->name, $folder->skills));
        self::assertSame(['pricing.md'], array_map(static fn ($document) => $document->source, $folder->knowledge));
        self::assertSame(['lunch'], array_map(static fn ($simulation) => $simulation->name, $folder->simulations ?? []));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function linksToNothing(): iterable
    {
        yield 'skill file' => ['skills/old.md'];
        yield 'file in a skill folder' => ['skills/report/old.txt'];
        yield 'knowledge document' => ['knowledge/old.md'];
        yield 'simulation file' => ['simulations/old.yaml'];
    }

    #[DataProvider('linksToNothing')]
    public function testALinkToNothingInAFolderIsRefusedAsOne(string $linked): void
    {
        $this->write('skills/report/SKILL.md', "---\ndescription: Write the report\n---\nWrite it.\n");
        $this->link($linked, 'gone');

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage("{$linked} is a link to nothing");
        Folder::load($this->dir);
    }

    public function testATopLevelFileLinkedToNothingIsNotThere(): void
    {
        $this->link('instructions.md', 'gone.md');
        $this->link('guardrail.md', 'gone.md');
        $this->link('knowledge/urls.yaml', 'gone.yaml');

        $folder = Folder::load($this->dir);

        self::assertSame(['', '', []], [$folder->instructions, $folder->guardrail, $folder->knowledgeUrls]);
        self::assertSame(['think'], array_map(static fn ($skill) => $skill->name, $folder->skills));
    }

    /**
     * Points $relative, under the agent directory, at $target, in place of whatever is there.
     */
    private function link(string $relative, string $target): void
    {
        $path = $this->dir . '/' . $relative;
        exec('rm -rf ' . escapeshellarg($path));
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0o777, true);
        }
        symlink($target, $path);
    }

    private function write(string $relative, string $contents): void
    {
        $path = $this->dir . '/' . $relative;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0o777, true);
        }
        file_put_contents($path, $contents);
    }

    /**
     * @return list<ToolDefinition> the definitions of the one tool group in agent.yaml
     */
    private function definitions(): array
    {
        $tools = Folder::load($this->dir)->settings->tools ?? [];
        self::assertCount(1, $tools);
        return $tools[0]->definitions ?? [];
    }
}
