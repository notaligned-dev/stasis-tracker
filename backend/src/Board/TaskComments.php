<?php

declare(strict_types=1);

namespace App\Board;

use App\Entity\User;

final class TaskComments
{
    public function __construct(private TaskCommentStore $store)
    {
    }

    public function list(User $account, string $reference): ?array
    {
        $taskId = $this->taskId($reference);

        return null === $taskId ? null : $this->store->list($taskId, $account->getId());
    }

    public function create(User $account, string $reference, ?\stdClass $input, bool $bearer): ?array
    {
        if (null === $taskId = $this->taskId($reference)) {
            return null;
        }

        $fields = null === $input ? [] : get_object_vars($input);
        $text = $fields['text'] ?? null;
        if (!is_string($text) || str_contains($text, "\0") || 1 !== preg_match('/[^\s\p{Z}]/u', $text)
            || [] !== array_diff_key($fields, ['text' => true, 'source' => true])) {
            throw new \InvalidArgumentException('invalid_comment');
        }

        $source = $bearer ? TaskCommentSource::Api : TaskCommentSource::Web;
        if (array_key_exists('source', $fields)) {
            $requested = is_string($fields['source']) ? TaskCommentSource::tryFrom($fields['source']) : null;
            if (!$bearer || null === $requested || TaskCommentSource::Web === $requested) {
                throw new \InvalidArgumentException('invalid_comment_source');
            }
            $source = $requested;
        }

        return $this->store->create($taskId, $account->getId(), $text, $source);
    }

    private function taskId(string $reference): ?int
    {
        if (1 !== preg_match('/\A[1-9][0-9]*\z/', $reference)) {
            return null;
        }

        $id = filter_var($reference, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]);

        return false === $id ? null : $id;
    }
}
