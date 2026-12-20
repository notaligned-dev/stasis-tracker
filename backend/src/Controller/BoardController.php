<?php

namespace App\Controller;

use App\Board\Boards;
use App\Board\BoardSelection;
use App\Board\SavedViewStore;
use App\Board\TaskFieldDisplay;
use App\Board\TaskFieldStore;
use App\Board\TaskSubtaskStore;
use App\Entity\Project;
use App\Entity\User;
use App\Project\Projects;
use App\Project\ProjectWriteGuard;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/api/projects/{id}', requirements: ['id' => '\d+', 'sectionId' => '\d+', 'taskId' => '\d+'])]
final class BoardController
{
    private const NAME_MAX_LENGTH = 255;

    public function __construct(
        private Projects $projects,
        private Boards $boards,
        private ProjectWriteGuard $writeGuard,
        private TaskFieldStore $taskFields,
        private TaskFieldDisplay $fieldDisplay,
        private BoardSelection $selection,
        private SavedViewStore $savedViews,
        private TaskSubtaskStore $subtasks,
    ) {
    }

    #[Route('/board', methods: ['GET'])]
    public function read(#[CurrentUser] ?User $user, string $id, Request $request): JsonResponse
    {
        $project = $this->resolveProject($user, $id);
        if ($project instanceof JsonResponse) {
            return $project;
        }
        $board = $this->boards->read($project->getId());
        foreach ($board['sections'] as $index => $section) {
            $board['sections'][$index]['tasks'] = array_map(fn (array $task): array => $this->taskData($project, $task), $section['tasks']);
        }
        $params = $request->query->all();
        $includeFields = 'fields' === ($params['include'] ?? null);
        $settings = array_intersect_key($params, array_flip(['layout', 'sort', 'query', 'filters']));
        $reference = array_intersect_key($params, array_flip(['savedView', 'savedViewId']));
        if ($reference) {
            if ($settings || count($reference) !== 1 || !is_string(reset($reference)) || '' === reset($reference)) {
                return $this->error('invalid_board_selection', Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $saved = $this->findSavedView($project->getId(), $user->getId(), $reference);
            if ($saved instanceof JsonResponse) {
                return $saved;
            }
            $settings = $saved['config'];
        } elseif (array_key_exists('filters', $settings)) {
            $settings['filters'] = is_string($settings['filters']) ? json_decode($settings['filters']) : null;
            if (!is_array($settings['filters'])) {
                return $this->error('invalid_board_selection', Response::HTTP_UNPROCESSABLE_ENTITY);
            }
        }
        $display = $includeFields || $settings ? $this->fieldDisplay->read($project->getId(), $user->getId()) : null;
        if ($settings) {
            $config = $this->selection->normalize($settings, $board['sections'], $display['definitions']);
            if (null === $config) {
                return $this->error('invalid_board_selection', Response::HTTP_UNPROCESSABLE_ENTITY);
            }
        }
        $fields = [];
        if ($includeFields || isset($config)) {
            $taskIds = array_column(array_merge(...array_column($board['sections'], 'tasks')), 'id');
            $fields = $this->taskFields->read($taskIds, $user->getId());
        }
        if (isset($config)) {
            $board = $this->selection->apply($board, $config, $fields, $user->getId(), $display['definitions']);
        }
        if ($includeFields) {
            foreach ($board['sections'] as &$section) {
                foreach ($section['tasks'] as &$task) {
                    $task['fields'] = $fields[$task['id']] ?? [];
                }
                unset($task);
            }
            unset($section);
            $board['fieldDisplay'] = $display;
        }
        $taskIds = array_column(array_merge(...array_column($board['sections'], 'tasks')), 'id');
        $links = $this->subtasks->visibleLinks($taskIds, $user->getId());
        foreach ($board['sections'] as &$section) {
            foreach ($section['tasks'] as &$task) {
                $relationships = $links[$task['id']] ?? [];
                if (isset($relationships['subtasks'])) {
                    $task['subtaskCount'] = count($relationships['subtasks']);
                }
                if (isset($relationships['parent'])) {
                    $task['parent'] = $relationships['parent'];
                }
            }
            unset($task);
        }
        unset($section);
        if (isset($saved)) {
            $board['savedView'] = $saved;
        }

        return $this->respond($board);
    }

    #[Route('/views', methods: ['GET'])]
    public function views(#[CurrentUser] ?User $user, string $id): JsonResponse
    {
        $project = $this->resolveProject($user, $id);
        if ($project instanceof JsonResponse) {
            return $project;
        }

        return $this->respond($this->savedViews->list($project->getId(), $user->getId()));
    }

    #[Route('/views', methods: ['POST'])]
    public function saveView(#[CurrentUser] ?User $user, string $id, Request $request): JsonResponse
    {
        $project = $this->resolveProject($user, $id, $request);
        if ($project instanceof JsonResponse) {
            return $project;
        }
        $input = json_decode($request->getContent());
        $name = is_string($input->name ?? null) ? trim($input->name) : '';
        $shared = $input instanceof \stdClass && property_exists($input, 'shared') ? $input->shared : false;
        if (!$input instanceof \stdClass || array_diff(array_keys(get_object_vars($input)), ['name', 'config', 'shared'])
            || !is_bool($shared) || !(($input->config ?? null) instanceof \stdClass)
            || str_contains($name, "\0") || 1 !== preg_match('/[^\s\p{Z}]/u', $name) || mb_strlen($name, 'UTF-8') > 100) {
            return $this->error('invalid_saved_view', Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $projectId = $project->getId();
        $sections = $this->boards->read($projectId)['sections'];
        $definitions = $this->fieldDisplay->read($projectId, $user->getId())['definitions'];
        $config = $this->selection->normalize(get_object_vars($input->config), $sections, $definitions, saving: true);
        if (null === $config) {
            return $this->error('invalid_saved_view', Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $saved = $this->savedViews->create($projectId, $user->getId(), $user->getUserIdentifier(), $name, $shared, $config);

        return match ($saved) {
            'project_not_found' => $this->error($saved, Response::HTTP_NOT_FOUND),
            'saved_view_name_taken' => $this->error($saved, Response::HTTP_CONFLICT),
            default => $this->respond($saved, Response::HTTP_CREATED),
        };
    }

    #[Route('/views/{viewId}', requirements: ['viewId' => '\d+'], methods: ['PATCH'])]
    public function shareView(#[CurrentUser] ?User $user, string $id, string $viewId, Request $request): JsonResponse
    {
        $project = $this->resolveProject($user, $id, $request);
        if ($project instanceof JsonResponse) {
            return $project;
        }
        $input = json_decode($request->getContent());
        if (!$input instanceof \stdClass || ['shared'] !== array_keys(get_object_vars($input)) || !is_bool($input->shared)) {
            return $this->error('invalid_saved_view', Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $viewId = $this->positiveId($viewId);
        $view = null === $viewId ? null : $this->savedViews->share($project->getId(), $user->getId(), $user->getUserIdentifier(), $viewId, $input->shared);

        return $this->found($view, 'saved_view_not_found');
    }

    private function findSavedView(int $projectId, int $accountId, array $reference): array|JsonResponse
    {
        $views = $this->savedViews->list($projectId, $accountId);
        if (isset($reference['savedViewId'])) {
            $id = $this->positiveId($reference['savedViewId']);
            foreach ($views as $view) {
                if ($view['id'] === $id) {
                    return $view;
                }
            }
        } else {
            $matches = array_values(array_filter($views, fn (array $view): bool => $view['name'] === $reference['savedView']));
            if (count($matches) > 1 && !$matches[0]['owned']) {
                return $this->error('ambiguous_saved_view', Response::HTTP_CONFLICT);
            }
            if ($matches) {
                return $matches[0];
            }
        }

        return $this->error('saved_view_not_found', Response::HTTP_NOT_FOUND);
    }

    #[Route('/board/fields/{view}', requirements: ['view' => 'board|list'], methods: ['PATCH'])]
    public function saveFieldDisplay(#[CurrentUser] ?User $user, string $id, string $view, Request $request): JsonResponse
    {
        $project = $this->resolveProject($user, $id, $request);
        if ($project instanceof JsonResponse) {
            return $project;
        }
        $input = json_decode($request->getContent());
        if (!$input instanceof \stdClass || ['keys'] !== array_keys(get_object_vars($input))
            || !is_array($input->keys) || !$this->fieldDisplay->replace($project->getId(), $user->getId(), $view, $input->keys)) {
            return $this->error('invalid_field_display', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->respond(['keys' => $input->keys]);
    }

    #[Route('/sections', methods: ['POST'])]
    public function createSection(#[CurrentUser] ?User $user, string $id, Request $request): JsonResponse
    {
        $project = $this->resolveProject($user, $id, $request, ownerOnly: true);
        if ($project instanceof JsonResponse) {
            return $project;
        }
        $name = $this->fields($request, ['name'])['name'] ?? null;
        if (null === $name) {
            return $this->error('invalid_section', Response::HTTP_BAD_REQUEST);
        }

        return $this->found($this->boards->createSection($project->getId(), $name), 'project_not_found', Response::HTTP_CREATED);
    }

    #[Route('/sections/{sectionId}', methods: ['PATCH'])]
    public function renameSection(#[CurrentUser] ?User $user, string $id, string $sectionId, Request $request): JsonResponse
    {
        $project = $this->resolveProject($user, $id, $request, ownerOnly: true);
        if ($project instanceof JsonResponse) {
            return $project;
        }
        $name = $this->fields($request, ['name'])['name'] ?? null;
        if (null === $name) {
            return $this->error('invalid_section', Response::HTTP_BAD_REQUEST);
        }
        $sectionId = $this->positiveId($sectionId);
        $section = null === $sectionId ? null : $this->boards->renameSection($project->getId(), $sectionId, $name);

        return $this->found($section, 'section_not_found');
    }

    #[Route('/tasks', methods: ['POST'])]
    public function createTask(#[CurrentUser] ?User $user, string $id, Request $request): JsonResponse
    {
        $project = $this->resolveProject($user, $id, $request);
        if ($project instanceof JsonResponse) {
            return $project;
        }
        $fields = $this->fields($request, ['name', 'description', 'sectionId']);
        if (!isset($fields['name'], $fields['sectionId'])) {
            return $this->error('invalid_task', Response::HTTP_BAD_REQUEST);
        }
        $task = $this->boards->createTask($project->getId(), $fields['sectionId'], $fields['name'], $fields['description'] ?? '', $user->getId());

        return $this->found($this->taskData($project, $task), 'section_not_found', Response::HTTP_CREATED);
    }

    #[Route('/tasks/{taskId}', methods: ['GET'])]
    public function readTask(#[CurrentUser] ?User $user, string $id, string $taskId): JsonResponse
    {
        $project = $this->resolveProject($user, $id);
        if ($project instanceof JsonResponse) {
            return $project;
        }
        $taskId = $this->positiveId($taskId);
        $task = null === $taskId ? null : $this->boards->findTask($project->getId(), $taskId);

        return $this->found($this->taskData($project, $task), 'task_not_found');
    }

    #[Route('/tasks/{taskId}', methods: ['PATCH'])]
    public function updateTask(#[CurrentUser] ?User $user, string $id, string $taskId, Request $request): JsonResponse
    {
        $project = $this->resolveProject($user, $id, $request);
        if ($project instanceof JsonResponse) {
            return $project;
        }
        $fields = $this->fields($request, ['name', 'description']);
        if (null === $fields) {
            return $this->error('invalid_task', Response::HTTP_BAD_REQUEST);
        }
        $taskId = $this->positiveId($taskId);
        $task = null === $taskId ? null : $this->boards->updateTask($project->getId(), $taskId, $fields['name'] ?? null, $fields['description'] ?? null, $user->getId());

        return $this->found($this->taskData($project, $task), 'task_not_found');
    }

    #[Route('/tasks/{taskId}/placements', methods: ['POST'])]
    public function placeTask(#[CurrentUser] ?User $user, string $id, string $taskId, Request $request): JsonResponse
    {
        $project = $this->resolveProject($user, $id, $request);
        if ($project instanceof JsonResponse) {
            return $project;
        }
        $fields = $this->fields($request, ['targetProjectId', 'sectionId']);
        if (!isset($fields['targetProjectId'], $fields['sectionId']) || $fields['targetProjectId'] === $project->getId()) {
            return $this->error('invalid_placement', Response::HTTP_BAD_REQUEST);
        }
        $target = $this->resolveProject($user, (string) $fields['targetProjectId']);
        if ($target instanceof JsonResponse || null !== $target->getArchivedAt()) {
            return $target instanceof JsonResponse ? $target : $this->error('project_not_found', Response::HTTP_NOT_FOUND);
        }
        $taskId = $this->positiveId($taskId);
        $result = null === $taskId ? 'task_not_found' : $this->boards->placeTask($project->getId(), $taskId, $target->getId(), $fields['sectionId'], $user->getId());

        return match ($result) {
            'task_not_found', 'section_not_found' => $this->error($result, Response::HTTP_NOT_FOUND),
            'placement_exists' => $this->error($result, Response::HTTP_CONFLICT),
            default => $this->respond($this->taskData($target, $result), Response::HTTP_CREATED),
        };
    }

    #[Route('/tasks/{taskId}/placement', methods: ['PATCH'])]
    public function moveTask(#[CurrentUser] ?User $user, string $id, string $taskId, Request $request): JsonResponse
    {
        $project = $this->resolveProject($user, $id, $request);
        if ($project instanceof JsonResponse) {
            return $project;
        }
        $fields = $this->fields($request, ['sectionId', 'beforeTaskId']);
        if (!isset($fields['sectionId'])) {
            return $this->error('invalid_move', Response::HTTP_BAD_REQUEST);
        }
        $taskId = $this->positiveId($taskId);
        $result = null === $taskId ? 'task_not_found' : $this->boards->moveTask($project->getId(), $taskId, $fields['sectionId'], $fields['beforeTaskId'] ?? null, $user->getId());

        return is_array($result) ? $this->respond($this->taskData($project, $result)) : $this->error($result, Response::HTTP_NOT_FOUND);
    }

    #[Route('/tasks/{taskId}/placement', methods: ['DELETE'])]
    public function removePlacement(#[CurrentUser] ?User $user, string $id, string $taskId, Request $request): JsonResponse
    {
        $project = $this->resolveProject($user, $id, $request);
        if ($project instanceof JsonResponse) {
            return $project;
        }
        $taskId = $this->positiveId($taskId);
        $result = null === $taskId ? 'task_not_found' : $this->boards->removePlacement($project->getId(), $taskId, $user->getId());

        return match ($result) {
            'task_not_found' => $this->error($result, Response::HTTP_NOT_FOUND),
            'archive_required', 'task_action_unavailable' => $this->error($result, Response::HTTP_CONFLICT),
            default => $this->respond($result),
        };
    }

    private function resolveProject(?User $user, string $id, ?Request $write = null, bool $ownerOnly = false): Project|JsonResponse
    {
        if (null === $user) {
            return $this->error('unauthenticated', Response::HTTP_UNAUTHORIZED);
        }
        if (null !== $write && $denied = $this->writeGuard->denial($user, $write)) {
            return $denied;
        }
        $id = $this->positiveId($id);
        if (null === $id) {
            return $this->error('project_not_found', Response::HTTP_NOT_FOUND);
        }
        $project = $ownerOnly ? $this->projects->findOwnedBy($user, $id) : $this->projects->findVisibleTo($user, $id);

        return null === $project || (null !== $write && null !== $project->getArchivedAt())
            ? $this->error('project_not_found', Response::HTTP_NOT_FOUND) : $project;
    }

    private function taskData(Project $project, ?array $task): ?array
    {
        if (null !== $task && null !== $key = $project->taskKey($task['id'])) {
            $task['key'] = $key;
        }

        return $task;
    }

    /** @return array{name?: string, description?: string, sectionId?: int, targetProjectId?: int, beforeTaskId?: ?int}|null */
    private function fields(Request $request, array $allowed): ?array
    {
        $payload = json_decode($request->getContent());
        if (!$payload instanceof \stdClass) {
            return null;
        }
        $fields = get_object_vars($payload);
        foreach ($fields as $field => $value) {
            if (!in_array($field, $allowed, true)) {
                return null;
            }
            if ('beforeTaskId' === $field && null === $value) {
                continue;
            }
            if (in_array($field, ['sectionId', 'targetProjectId', 'beforeTaskId'], true)) {
                if (!is_int($value) || null === $this->positiveId($value)) {
                    return null;
                }
            } elseif (!is_string($value) || str_contains($value, "\0")) {
                return null;
            }
        }
        if (isset($fields['name'])) {
            $name = trim($fields['name']);
            if (1 !== preg_match('/\S/u', $name) || mb_strlen($name, 'UTF-8') > self::NAME_MAX_LENGTH) {
                return null;
            }
            $fields['name'] = $name;
        }

        return [] === $fields ? null : $fields;
    }

    private function positiveId(int|string $id): ?int
    {
        $id = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]);

        return false === $id ? null : $id;
    }

    private function found(?array $data, string $missing, int $status = Response::HTTP_OK): JsonResponse
    {
        return null === $data ? $this->error($missing, Response::HTTP_NOT_FOUND) : $this->respond($data, $status);
    }

    private function error(string $error, int $status): JsonResponse
    {
        return $this->respond(['error' => $error], $status);
    }

    private function respond(array $data, int $status = Response::HTTP_OK): JsonResponse
    {
        return new JsonResponse($data, $status, ['Cache-Control' => 'no-store']);
    }
}
