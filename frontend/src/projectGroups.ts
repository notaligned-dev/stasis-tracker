import type { Project, ProjectSection } from './projectApi'

export type ProjectGroup = { id: number; name: string; ownerId?: number; projects: Project[] }

export const projectSectionsChangeKey = 'stasis.project-sections-change'

export function announceProjectSectionsChange() {
  try {
    window.localStorage.setItem(projectSectionsChangeKey, String(Date.now()) + ':' + Math.random())
  } catch {
    // The sidebar still refreshes when the user returns to the tab.
  }
}

export function groupProjects(projects: Project[], sections: ProjectSection[]): ProjectGroup[] {
  const groups = new Map<number, ProjectGroup>(sections.map(section => [section.id, { ...section, projects: [] }]))
  const ungrouped: ProjectGroup = { id: 0, name: 'Без раздела', projects: [] }
  for (const project of projects) {
    const group = project.projectSectionId === undefined ? ungrouped : groups.get(project.projectSectionId) ?? ungrouped
    group.projects.push(project)
  }
  return ungrouped.projects.length > 0 ? [...groups.values(), ungrouped] : [...groups.values()]
}
