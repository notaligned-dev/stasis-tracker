<script setup lang="ts">
import { nextTick, onBeforeUnmount, ref, watch } from 'vue'
import { addTaskComment, listTaskComments, ProjectRequestError, type TaskComment } from './projectApi'

const props = withDefaults(defineProps<{ taskId: number; accountId: number; inPanel?: boolean; active?: boolean }>(), {
  active: true,
})
const emit = defineEmits<{ unauthenticated: [] }>()
const dateFormat = new Intl.DateTimeFormat('ru-RU', { dateStyle: 'medium', timeStyle: 'short' })
const comments = ref<TaskComment[]>([])
const list = ref<HTMLElement | null>(null)
const draft = ref('')
const loading = ref(false)
const ready = ref(false)
const pending = ref(false)
const loadError = ref('')
const sendError = ref('')
let readController: AbortController | undefined
let disposed = false

function accessDenied(error: unknown) {
  return error instanceof ProjectRequestError && (
    error.status === 401 || error.status === 404 || error.code === 'session_changed' ||
    (error.status === 403 && error.code !== 'invalid_csrf_token')
  )
}

async function loadComments() {
  readController?.abort()
  comments.value = []
  ready.value = false
  loadError.value = ''
  loading.value = true

  // If the tab reopened during POST, read after it settles so GET sees the committed timeline.
  if (pending.value) return

  const controller = new AbortController()
  readController = controller
  try {
    const timeline = await listTaskComments(props.taskId, controller.signal)
    if (controller.signal.aborted) return
    comments.value = timeline
    ready.value = true
  } catch (error) {
    if (controller.signal.aborted) return
    loadError.value = accessDenied(error) ? 'Обсуждение недоступно.' : 'Не удалось загрузить комментарии.'
    if (error instanceof ProjectRequestError && error.status === 401) emit('unauthenticated')
  } finally {
    if (readController === controller) {
      readController = undefined
      loading.value = false
    }
  }
}

async function send() {
  if (!props.active || !ready.value || pending.value || !draft.value.trim()) return
  pending.value = true
  sendError.value = ''
  try {
    const comment = await addTaskComment(props.taskId, draft.value, props.accountId)
    if (disposed) return
    draft.value = ''
    if (!props.active || !ready.value) return
    comments.value = [...comments.value, comment]
      .sort((previous, next) => previous.createdAt.localeCompare(next.createdAt) || previous.id - next.id)
    await nextTick()
    if (props.active && ready.value && props.inPanel && list.value) list.value.scrollTop = list.value.scrollHeight
  } catch (error) {
    if (disposed) return
    if (accessDenied(error)) {
      ready.value = false
      comments.value = []
      loadError.value = 'Обсуждение недоступно.'
    } else {
      sendError.value = 'Не удалось отправить комментарий.'
    }
  } finally {
    pending.value = false
    if (!disposed && props.active && loading.value) void loadComments()
  }
}

watch(() => props.active, active => {
  if (active) {
    void loadComments()
  } else {
    readController?.abort()
    readController = undefined
    ready.value = false
    loading.value = false
    comments.value = []
  }
}, { immediate: true, flush: 'sync' })

onBeforeUnmount(() => {
  disposed = true
  readController?.abort()
})
</script>

<template>
  <section class="task-comments" :class="{ 'in-panel': inPanel }" :aria-label="inPanel ? undefined : 'Комментарии'">
    <h3 v-if="!inPanel">Комментарии</h3>
    <div ref="list" class="comment-list" :tabindex="inPanel && comments.length ? 0 : undefined">
      <p v-if="loading" class="comment-state" role="status">Загружаем комментарии…</p>
      <template v-else-if="loadError">
        <p class="message" role="alert">{{ loadError }}</p>
        <button class="button" type="button" @click="loadComments">Повторить</button>
      </template>
      <p v-else-if="ready && !comments.length" class="comment-state">Комментариев пока нет.</p>
      <ol v-else-if="comments.length" aria-label="Лента комментариев">
        <li v-for="comment in comments" :key="comment.id">
          <div class="comment-meta">
            <div class="comment-author">
              <strong>{{ comment.author.login }}</strong>
              <span v-if="comment.source !== 'web'" class="comment-source">{{ comment.source === 'ai' ? 'ИИ' : 'API' }}</span>
            </div>
            <time :datetime="comment.createdAt">{{ dateFormat.format(new Date(comment.createdAt)) }}</time>
          </div>
          <p class="comment-body">{{ comment.text }}</p>
        </li>
      </ol>
    </div>

    <form class="form-stack comment-form" aria-label="Новый комментарий" :aria-busy="pending" @submit.prevent="send">
      <textarea v-model="draft" aria-label="Комментарий" placeholder="Написать комментарий…" :readonly="pending" rows="2" />
      <p v-if="sendError" class="message" role="alert">{{ sendError }}</p>
      <button class="button button-primary" type="submit" :disabled="!ready || pending || !draft.trim()">
        {{ pending ? 'Отправляем…' : 'Отправить' }}
      </button>
    </form>
  </section>
</template>

<style scoped>
.task-comments {
  padding-top: 0.85rem;
  border-top: 1px solid var(--color-border);
  min-width: 0;
}

h3 {
  margin: 0 0 0.75rem;
  font-size: 1.05rem;
}

.in-panel {
  display: grid;
  grid-template-rows: minmax(0, 1fr) auto;
  min-height: 0;
  padding: 0;
  border-top: 0;
}

.in-panel .comment-list {
  overflow: auto;
  overscroll-behavior: contain;
  scrollbar-color: var(--color-scrollbar) transparent;
}

.comment-list ol {
  margin: 0;
  padding: 0;
  list-style: none;
}

.comment-list li {
  padding: 0.65rem 0;
  font-size: 0.875rem;
  line-height: 1.4;
}

.comment-list li + li {
  border-top: 1px solid var(--color-border);
}

.comment-meta, .comment-author {
  display: flex;
  align-items: baseline;
  flex-wrap: wrap;
  gap: 0.2rem 0.55rem;
  overflow-wrap: anywhere;
}

.comment-meta {
  justify-content: space-between;
}

.comment-meta time {
  color: var(--color-muted);
  font-size: 0.75rem;
}

.comment-source {
  flex: 0 0 auto;
  border: 1px solid var(--color-field-border);
  border-radius: 0.25rem;
  padding: 0 0.3rem;
  font-size: 0.65rem;
  font-weight: 600;
  line-height: 1.5;
}

.comment-body {
  margin: 0.2rem 0 0;
  overflow-wrap: anywhere;
  white-space: pre-wrap;
}

.comment-state {
  margin: 0.4rem 0 0.65rem;
  color: var(--color-muted);
}

.comment-form {
  margin-top: 0.55rem;
  gap: 0.5rem;
}

.comment-form .button {
  justify-self: end;
}

.in-panel .comment-form {
  border-top: 1px solid var(--color-border);
  padding-top: 0.55rem;
}

.in-panel textarea {
  max-height: 9rem;
}

@media (max-width: 46rem) {
  .comment-list li {
    padding-block: 0.45rem;
  }

  .task-comments:not(.in-panel) textarea {
    field-sizing: content;
    min-height: 5rem;
    max-height: 12rem;
    font-size: 0.9375rem;
    line-height: 1.4;
  }

  .in-panel .comment-list li {
    padding-block: 0.18rem;
  }

  .in-panel .comment-form {
    margin-top: 0.2rem;
    padding-top: 0.35rem;
  }

  .in-panel textarea {
    height: 3rem;
    min-height: 3rem;
    resize: none;
  }
}
</style>
