<?php

namespace App\Http\Controllers\Soc;

use App\Http\Controllers\Controller;
use App\Jobs\RunAssistantMessageJob;
use App\Models\AssistantConversation;
use App\Models\AssistantMessage;
use App\Models\User;
use App\Support\AssistantPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class AssistantController extends Controller
{
    public function index(Request $request): Response
    {
        $conversations = $this->user($request)
            ->assistantConversations()
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->limit(50)
            ->get();

        return Inertia::render('assistant/Index', [
            'conversations' => $conversations
                ->map(AssistantPresenter::conversation(...))
                ->all(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'title' => ['nullable', 'string', 'max:120'],
        ]);

        $title = isset($validated['title']) ? trim((string) $validated['title']) : null;

        $conversation = $this->user($request)->assistantConversations()->create([
            'title' => $title === '' ? null : $title,
        ]);

        return response()->json([
            'conversation' => AssistantPresenter::conversation($conversation),
        ], 201);
    }

    public function show(Request $request, string $conversation): JsonResponse
    {
        $model = $this->ownedConversation($request, $conversation);

        return response()->json([
            'conversation' => AssistantPresenter::conversation($model),
            'messages' => $model->messages()
                ->orderBy('id')
                ->get()
                ->map(AssistantPresenter::message(...))
                ->all(),
        ]);
    }

    public function storeMessage(Request $request, string $conversation): JsonResponse
    {
        $model = $this->ownedConversation($request, $conversation);

        $validated = $request->validate([
            'content' => ['required', 'string', 'max:4000'],
        ]);

        $content = trim((string) $validated['content']);

        if ($content === '') {
            throw ValidationException::withMessages([
                'content' => 'The message must not be empty.',
            ]);
        }

        $userMessage = $model->messages()->create([
            'role' => AssistantMessage::ROLE_USER,
            'content' => $content,
            'status' => AssistantMessage::STATUS_COMPLETED,
        ]);

        $assistantMessage = $model->messages()->create([
            'role' => AssistantMessage::ROLE_ASSISTANT,
            'content' => null,
            'status' => AssistantMessage::STATUS_PENDING,
        ]);

        if ($model->title === null) {
            $model->title = Str::limit($content, 60);
        }
        $model->touch();

        RunAssistantMessageJob::dispatch($model->id, $assistantMessage->id)
            ->onQueue('agents');

        return response()->json([
            'conversation' => AssistantPresenter::conversation($model->fresh() ?? $model),
            'userMessage' => AssistantPresenter::message($userMessage),
            'assistantMessage' => AssistantPresenter::message($assistantMessage),
        ], 201);
    }

    public function destroy(Request $request, string $conversation): JsonResponse
    {
        $model = $this->ownedConversation($request, $conversation);
        $model->delete();

        return response()->json(['deleted' => true]);
    }

    private function ownedConversation(Request $request, string $conversationId): AssistantConversation
    {
        /** @var AssistantConversation $model */
        $model = $this->user($request)
            ->assistantConversations()
            ->whereKey($conversationId)
            ->firstOrFail();

        return $model;
    }

    private function user(Request $request): User
    {
        $user = $request->user();

        if (! $user instanceof User) {
            abort(401);
        }

        return $user;
    }
}
