<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Mcp\Schema\SchemaValidator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SchemaValidatorTest extends TestCase
{
    private SchemaValidator $validator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->validator = new SchemaValidator;
    }

    /**
     * @return array<string, mixed>
     */
    private function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'query' => ['type' => 'string', 'minLength' => 2, 'maxLength' => 10],
                'page' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'default' => 1],
                'ratio' => ['type' => 'number', 'exclusiveMinimum' => 0, 'exclusiveMaximum' => 1],
                'flag' => ['type' => 'boolean'],
                'mode' => ['type' => 'string', 'enum' => ['fast', 'slow']],
                'confirm' => ['type' => 'boolean', 'const' => true],
                'since' => ['type' => 'string', 'format' => 'date'],
                'tags' => ['type' => 'array', 'items' => ['type' => 'string'], 'minItems' => 1, 'uniqueItems' => true],
            ],
            'required' => ['query'],
            'additionalProperties' => false,
        ];
    }

    #[Test]
    public function it_accepts_a_valid_object(): void
    {
        $errors = $this->validator->validate($this->schema(), [
            'query' => 'impeller',
            'page' => 2,
            'ratio' => 0.5,
            'flag' => true,
            'mode' => 'fast',
            'confirm' => true,
            'since' => '2025-01-31',
            'tags' => ['a', 'b'],
        ]);

        $this->assertSame([], $errors);
    }

    #[Test]
    public function it_reports_missing_required_properties(): void
    {
        $errors = $this->validator->validate($this->schema(), ['page' => 1]);

        $this->assertContains('value: missing required property "query".', $errors);
    }

    #[Test]
    public function it_reports_unknown_properties_when_additional_properties_is_false(): void
    {
        $errors = $this->validator->validate($this->schema(), ['query' => 'ab', 'nope' => 1]);

        $this->assertNotEmpty($errors);
        $this->assertStringContainsString('unknown property "nope"', $errors[0]);
        $this->assertStringContainsString('Allowed:', $errors[0]);
    }

    #[Test]
    public function it_reports_type_mismatches_with_both_types_named(): void
    {
        $errors = $this->validator->validate($this->schema(), ['query' => 'ab', 'page' => 'three']);

        $this->assertSame(['page: expected integer, got string.'], $errors);
    }

    #[Test]
    public function it_enforces_string_length(): void
    {
        $short = $this->validator->validate($this->schema(), ['query' => 'a']);
        $long = $this->validator->validate($this->schema(), ['query' => str_repeat('x', 11)]);

        $this->assertSame(['query: must be at least 2 characters.'], $short);
        $this->assertSame(['query: must be at most 10 characters.'], $long);
    }

    #[Test]
    public function it_enforces_numeric_bounds(): void
    {
        $errors = $this->validator->validate($this->schema(), ['query' => 'ab', 'page' => 51]);
        $this->assertSame(['page: must be less than or equal to 50.'], $errors);

        $errors = $this->validator->validate($this->schema(), ['query' => 'ab', 'page' => 0]);
        $this->assertSame(['page: must be greater than or equal to 1.'], $errors);
    }

    #[Test]
    public function it_enforces_exclusive_bounds(): void
    {
        $this->assertSame(
            ['ratio: must be greater than 0.'],
            $this->validator->validate($this->schema(), ['query' => 'ab', 'ratio' => 0]),
        );

        $this->assertSame(
            ['ratio: must be less than 1.'],
            $this->validator->validate($this->schema(), ['query' => 'ab', 'ratio' => 1]),
        );
    }

    #[Test]
    public function it_enforces_enums_and_lists_the_allowed_values(): void
    {
        $errors = $this->validator->validate($this->schema(), ['query' => 'ab', 'mode' => 'medium']);

        $this->assertCount(1, $errors);
        $this->assertStringContainsString('must be one of "fast", "slow"', $errors[0]);
    }

    #[Test]
    public function const_true_rejects_false(): void
    {
        $this->assertSame(
            ['confirm: must be true.'],
            $this->validator->validate($this->schema(), ['query' => 'ab', 'confirm' => false]),
        );
    }

    #[Test]
    public function it_validates_the_date_format_strictly(): void
    {
        $this->assertSame([], $this->validator->validate($this->schema(), ['query' => 'ab', 'since' => '2025-02-28']));

        $this->assertSame(
            ['since: must be a date in YYYY-MM-DD format.'],
            $this->validator->validate($this->schema(), ['query' => 'ab', 'since' => '2025-02-31']),
        );

        $this->assertSame(
            ['since: must be a date in YYYY-MM-DD format.'],
            $this->validator->validate($this->schema(), ['query' => 'ab', 'since' => '31/01/2025']),
        );
    }

    #[Test]
    public function it_validates_arrays_and_their_items(): void
    {
        $this->assertSame(
            ['tags: must contain at least 1 item(s).'],
            $this->validator->validate($this->schema(), ['query' => 'ab', 'tags' => []]),
        );

        $this->assertSame(
            ['tags: items must be unique.'],
            $this->validator->validate($this->schema(), ['query' => 'ab', 'tags' => ['a', 'a']]),
        );

        $this->assertSame(
            ['tags[1]: expected string, got integer.'],
            $this->validator->validate($this->schema(), ['query' => 'ab', 'tags' => ['a', 2]]),
        );
    }

    #[Test]
    public function a_whole_float_satisfies_an_integer_type(): void
    {
        // JSON has a single number type, so 3.0 off the wire is a valid integer.
        $this->assertSame([], $this->validator->validate($this->schema(), ['query' => 'ab', 'page' => 3.0]));
        $this->assertNotSame([], $this->validator->validate($this->schema(), ['query' => 'ab', 'page' => 3.5]));
    }

    #[Test]
    public function it_applies_defaults_without_overwriting_supplied_values(): void
    {
        $this->assertSame(
            ['query' => 'ab', 'page' => 1],
            $this->validator->applyDefaults($this->schema(), ['query' => 'ab']),
        );

        $this->assertSame(
            ['query' => 'ab', 'page' => 9],
            $this->validator->applyDefaults($this->schema(), ['query' => 'ab', 'page' => 9]),
        );
    }

    #[Test]
    public function it_collects_every_error_rather_than_stopping_at_the_first(): void
    {
        $errors = $this->validator->validate($this->schema(), [
            'query' => 'a',
            'mode' => 'medium',
            'confirm' => false,
        ]);

        $this->assertCount(3, $errors);
    }

    #[Test]
    public function it_flags_schema_keywords_it_does_not_implement(): void
    {
        $unsupported = $this->validator->unsupportedKeywords([
            'type' => 'object',
            'properties' => [
                'a' => ['type' => 'string', 'contentEncoding' => 'base64'],
            ],
            'patternProperties' => [],
        ]);

        $this->assertEqualsCanonicalizing(['patternProperties', 'contentEncoding'], $unsupported);
    }
}
