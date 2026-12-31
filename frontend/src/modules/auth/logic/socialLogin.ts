type SocialProvider = "google" | "github"

const providerLabels: Record<SocialProvider, string> = {
  google: "Google",
  github: "GitHub",
}

const errorMessages: Record<string, string> = {
  cancelled: "Sign-in was cancelled. You can try again.",
  expired: "That sign-in attempt expired. Please try again.",
  unavailable: "The sign-in provider is not responding. Please try again in a moment.",
  no_verified_email: "Your provider account has no verified email address. Verify one there, then try again.",
  other_account_connected: "Your account is already connected to a different account at this provider.",
  signup_limit: "We cannot create more accounts today. Please try again tomorrow.",
  signup_invited_only: "Only invited people can create an account here. Please open the link in your invitation and use the email address it was sent to.",
  signup_network_limit: "Too many accounts were created from your network today. Please try again tomorrow.",
  already_connected: "That account is already connected to a CurlyDots user.",
}

const socialErrorMessage = (code: unknown): string | null =>
  typeof code === "string" && code ? (errorMessages[code] ?? "Sign-in did not work. Please try again.") : null

export type { SocialProvider }
export { providerLabels, socialErrorMessage }
