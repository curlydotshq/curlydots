import { SUPPORT_EMAIL } from "../../../siteLinks.ts"

type SupportRequestKind = "gdpr-export" | "account-deletion"

interface SupportRequestAccount {
  email?: string
  publicId?: string
}

interface SupportVisibilityUser {
  billing_enabled?: boolean
}

const requestCopy: Record<SupportRequestKind, { subject: string; intro: string }> = {
  "gdpr-export": {
    subject: "GDPR data export request",
    intro: "I would like to request a GDPR export of my personal data for my CurlyDots account.",
  },
  "account-deletion": {
    subject: "Account deletion request",
    intro: "I would like to request the permanent deletion of my CurlyDots account.",
  },
}

const canRequestAccountSupport = (user?: SupportVisibilityUser | null): boolean => user?.billing_enabled === true

const buildSupportMailto = (kind: SupportRequestKind, account: SupportRequestAccount = {}): string => {
  const { subject, intro } = requestCopy[kind]
  const details: string[] = []
  const email = account.email?.trim()
  const publicId = account.publicId?.trim()

  if (email) {
    details.push(`Account email: ${email}`)
  }

  if (publicId) {
    details.push(`Account ID: ${publicId}`)
  }

  const bodyLines = ["Hello,", "", intro]

  if (details.length > 0) {
    bodyLines.push("", ...details)
  }

  const body = `${bodyLines.join("\r\n")}\r\n`

  return `mailto:${SUPPORT_EMAIL}?subject=${encodeURIComponent(subject)}&body=${encodeURIComponent(body)}`
}

export type { SupportRequestAccount, SupportRequestKind, SupportVisibilityUser }
export { buildSupportMailto, canRequestAccountSupport }
