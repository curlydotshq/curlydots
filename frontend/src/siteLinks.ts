/** Set per installation when the frontend is built. Links without an address are not shown. */
const env = import.meta.env as ImportMetaEnv | undefined

const SUPPORT_EMAIL: string = env?.VITE_SUPPORT_EMAIL ?? ""
const CONTACT_URL: string = env?.VITE_CONTACT_URL ?? ""
const PRIVACY_URL: string = env?.VITE_PRIVACY_URL ?? ""
const TERMS_URL: string = env?.VITE_TERMS_URL ?? ""
const IMPRINT_URL: string = env?.VITE_IMPRINT_URL ?? ""

export { CONTACT_URL, IMPRINT_URL, PRIVACY_URL, SUPPORT_EMAIL, TERMS_URL }
