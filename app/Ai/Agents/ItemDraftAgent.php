<?php

declare(strict_types=1);

namespace App\Ai\Agents;

use App\Ai\ItemDrafts\DraftPrompt;
use App\Enums\ItemType;
use App\Support\Drafts\DraftValidator;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasStructuredOutput;
use Laravel\Ai\Promptable;

/**
 * Drafts practice items from one section of course material. The schema
 * describes the shape we ask for; the answer is still treated as
 * untrusted input and checked by {@see DraftValidator}.
 */
final class ItemDraftAgent implements Agent, HasStructuredOutput
{
    use Promptable;

    public function instructions(): string
    {
        return DraftPrompt::current()->instructions;
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'items' => $schema->array()
                ->items($schema->object([
                    'type' => $schema->string()->enum(array_map(fn (ItemType $type): string => $type->value, ItemType::cases()))->required(),
                    'prompt' => $schema->string()->required(),
                    'choices' => $schema->array()->items($schema->string())->required(),
                    'correct_choice' => $schema->integer()->nullable()->required(),
                    'accepted_answers' => $schema->array()->items($schema->string())->required(),
                    'quote' => $schema->string()->required(),
                    'quote_start' => $schema->integer()->min(0)->required(),
                ])->withoutAdditionalProperties())
                ->required(),
        ];
    }
}
