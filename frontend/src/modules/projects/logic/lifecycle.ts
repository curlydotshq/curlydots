interface SaveProjectNameState {
  draft: string
  currentName: string
  canManage: boolean
  saving: boolean
}

const canManageProjectLifecycle = (role: string | undefined): boolean => role === "owner" || role === "admin"

const normalizeProjectName = (value: string): string => value.trim()

const canSaveProjectName = ({ draft, currentName, canManage, saving }: SaveProjectNameState): boolean => {
  if (!canManage || saving) {
    return false
  }
  const normalized = normalizeProjectName(draft)
  return normalized.length > 0 && normalized !== normalizeProjectName(currentName)
}

const matchesDeleteConfirmation = (confirmationInput: string, projectName: string): boolean =>
  projectName.length > 0 && confirmationInput.normalize("NFC") === projectName.normalize("NFC")

export type { SaveProjectNameState }
export { canManageProjectLifecycle, canSaveProjectName, matchesDeleteConfirmation, normalizeProjectName }
