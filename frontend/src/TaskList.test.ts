// @vitest-environment happy-dom

import { mount } from '@vue/test-utils'
import { expect, test } from 'vitest'
import TaskList from './TaskList.vue'

test('shows dates without a timezone shift and only filled custom fields in numeric ID order', () => {
  const wrapper = mount(TaskList, {
    props: {
      disabled: false,
      sections: [{
        id: 1, name: 'К работе', tasks: [
          { id: 13, name: 'Общая задача', description: '', sectionId: 1, position: 0, fields: [
            { key: 'deadline', name: 'Срок', type: 'date', value: '2028-02-29' },
            { key: 'field_1', name: 'Проверяющий', type: 'text', value: 'Анна Волкова' },
            { key: 'field_2', name: 'Дата прогона', type: 'date', value: null },
          ] },
          { id: 2, name: 'Старая задача', description: '', sectionId: 1, position: 1 },
        ],
      }],
    },
  })

  const rows = wrapper.findAll('.task-list-row')
  expect(rows[0]?.text()).toContain('Старая задача')
  expect(rows[1]?.text()).toContain('29.02.2028')
  expect(rows[1]?.text()).toContain('Анна Волкова')
  expect(rows[1]?.text()).not.toContain('Дата прогона')
})
