import type { TeamMember } from "../types"

type TeamRole = TeamMember["role"]
type AssignableTeamRole = Exclude<TeamRole, "owner">

interface AssignableRoleOption {
  value: AssignableTeamRole
  label: string
  description: string
}

interface TeamRoleDefinition {
  value: TeamRole
  label: string
  summary: string
  capabilities: string[]
  note?: string
}

const ROLE_LABELS: Record<TeamRole, string> = {
  member: "Member",
  admin: "Admin",
  owner: "Owner",
}

const ROLE_ARTICLES: Record<TeamRole, string> = {
  member: "a Member",
  admin: "an Admin",
  owner: "an Owner",
}

const ASSIGNABLE_ROLE_OPTIONS: readonly AssignableRoleOption[] = [
  {
    value: "member",
    label: ROLE_LABELS.member,
    description: "Create projects, edit project settings and translations, and manage their own API tokens.",
  },
  {
    value: "admin",
    label: ROLE_LABELS.admin,
    description:
      "Everything in Member, plus rename and delete projects, change roles, remove non-owner members, revoke invitations, and manage team API tokens.",
  },
]

const INVITATION_ROLE_DESCRIPTIONS: Record<AssignableTeamRole, string> = {
  member: "As a Member, you can create projects, edit project settings and translations, and manage your own API tokens.",
  admin:
    "As an Admin, you get Member access plus renaming and deleting projects, changing roles, removing non-owner members, revoking invitations, and managing team API tokens.",
}

const getAssignableRoleOptions = (): AssignableRoleOption[] => ASSIGNABLE_ROLE_OPTIONS.map((option) => ({ ...option }))

const getAssignableRoleOption = (role: AssignableTeamRole): AssignableRoleOption => {
  const match = ASSIGNABLE_ROLE_OPTIONS.find((option) => option.value === role)
  return match ? { ...match } : { ...ASSIGNABLE_ROLE_OPTIONS[0] }
}

const getOwnerOnlyNote = (billingEnabled: boolean): string =>
  billingEnabled
    ? "Only the team owner can invite or resend invitations, manage the AI provider key, manage billing, or rename or delete the team."
    : "Only the team owner can invite or resend invitations, manage the AI provider key, or rename or delete the team."

const getTeamRoleDefinitions = (billingEnabled: boolean): TeamRoleDefinition[] => [
  {
    value: "member",
    label: ROLE_LABELS.member,
    summary: "Work on projects, translations, and your own API tokens.",
    capabilities: [
      "Create projects, edit project settings, and manage translations, glossary, questions, and QA",
      "Create and manage your own API tokens and connect the CLI",
      billingEnabled
        ? "View members, pending invitations, AI usage, AI key status, and billing overview"
        : "View members, pending invitations, AI usage, and AI key status",
    ],
  },
  {
    value: "admin",
    label: ROLE_LABELS.admin,
    summary: "Everything in Member, plus project lifecycle, member management, and team API tokens.",
    capabilities: [
      "Rename and delete projects",
      "Change other people's roles (Member / Admin), remove non-owner members, and revoke pending invitations",
      "View and manage any teammate's API tokens for this team",
    ],
    note: billingEnabled
      ? "Cannot invite or resend invitations, manage the AI provider key, manage billing, or rename or delete the team."
      : "Cannot invite or resend invitations, manage the AI provider key, or rename or delete the team.",
  },
  {
    value: "owner",
    label: ROLE_LABELS.owner,
    summary: billingEnabled
      ? "Everything in Admin, plus invitations, AI provider key, billing, and the team itself."
      : "Everything in Admin, plus invitations, the AI provider key, and the team itself.",
    capabilities: [
      "Invite new members and resend pending invitations",
      "Add, replace, or remove the team's AI provider key and choose its model",
      ...(billingEnabled ? ["Manage the plan, AI credit, invoice details, and billing portal"] : []),
      "Rename or delete the team",
    ],
    note: "Assigned to the team creator. Owners cannot leave, be removed, or have their role changed.",
  },
]

const formatRoleWithArticle = (role: TeamRole): string => ROLE_ARTICLES[role]

const getInvitationRoleDescription = (role: AssignableTeamRole): string => INVITATION_ROLE_DESCRIPTIONS[role]

export type { AssignableRoleOption, AssignableTeamRole, TeamRole, TeamRoleDefinition }
export {
  formatRoleWithArticle,
  getAssignableRoleOption,
  getAssignableRoleOptions,
  getInvitationRoleDescription,
  getOwnerOnlyNote,
  getTeamRoleDefinitions,
}
