<?php

namespace App\Support;

use App\Models\AssistantConversation;
use App\Models\AssistantMessage;

final class AssistantPresenter
{
    /**
     * @return array{id: int, title: string|null, updatedAt: string|null}
     */
    public static function conversation(AssistantConversation $conversation): array
    {
        return [
            'id' => $conversation->id,
            'title' => $conversation->title,
            'updatedAt' => $conversation->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @return array{id: int, role: string, content: string|null, status: string, steps: list<array{step: int, thought: string, toolCalled: string|null, toolParameters: array<string, mixed>|null, toolResult: string|null}>, errorMessage: string|null, createdAt: string|null}
     */
    public static function message(AssistantMessage $message): array
    {
        return [
            'id' => $message->id,
            'role' => $message->role,
            'content' => $message->content,
            'status' => $message->status,
            'steps' => self::steps($message->steps),
            'errorMessage' => $message->error_message,
            'createdAt' => $message->created_at?->toIso8601String(),
        ];
    }

    /**
     * @param  array<int, mixed>|null  $steps
     * @return list<array{step: int, thought: string, toolCalled: string|null, toolParameters: array<string, mixed>|null, toolResult: string|null}>
     */
    public static function steps(?array $steps): array
    {
        if ($steps === null) {
            return [];
        }

        $presented = [];

        foreach ($steps as $step) {
            if (! is_array($step)) {
                continue;
            }

            $presented[] = [
                'step' => (int) ($step['step'] ?? 0),
                'thought' => (string) ($step['thought'] ?? ''),
                'toolCalled' => isset($step['tool_called']) ? (string) $step['tool_called'] : null,
                'toolParameters' => is_array($step['tool_parameters'] ?? null) ? $step['tool_parameters'] : null,
                'toolResult' => isset($step['tool_result']) ? (string) $step['tool_result'] : null,
            ];
        }

        return $presented;
    }
}
