import { parseLanguageToken } from "../../projects/languageTokens.ts"

/** The agent instructions from the docs, plus the project to use. */
const agentPrompt = (projectId: string, language: string) => `Set up CurlyDots translations in this repository. Implement and test the integration.

Use the CurlyDots project with the ID ${projectId}. Its source language is ${language}.

First, read and analyze the CurlyDots documentation. Start with the Quickstart and follow the relevant guides for the CLI, parsers, and delivery.
- CurlyDots Docs — https://docs.curlydots.com/
- Quickstart — https://docs.curlydots.com/getting-started/quickstart/
- Parsers — https://docs.curlydots.com/cli/parsers/
- Push Source Strings — https://docs.curlydots.com/delivery/push-translation-keys/
- Consume Translations from the CDN — https://docs.curlydots.com/delivery/consume-translations-from-cdn/
- GitHub Pull-Request Workflow — https://docs.curlydots.com/delivery/github-pr-workflow/

Inspect the repository for its framework, i18n library, source strings, locale files, and build or CI workflows. Reuse its conventions and preserve existing translations. If the repository already contains target-language translation files, run \`curlydots translations initial-import\` once to import them, generate the glossary, and audit them for issues; use \`curlydots translations push\` for day-to-day updates.

Identify the CurlyDots project, source language, target languages, and delivery method. Ask me about any choices you cannot infer. Use CDN delivery for runtime loading or GitHub pull requests for versioned translation files.

Follow the guides to configure the project and parser for the actual files. For CDN delivery, set up the CLI upload and load translations for the active locale in the app. For GitHub delivery, configure repository sync and file generation for translation PRs.

Keep secrets out of the repository. Let me handle interactive sign-in. Confirm with me before uploading source strings or code context, changing remote settings, or pushing commits.

Run the relevant checks and verify a source string in a target language where possible. Summarize the changes, test results, and any remaining setup steps with exact commands.`

/** What a new user copies: a prompt for a coding agent, or the commands to run. The push reads `src/locales/<language>.json`. */
const firstUpload = (projectId: string, defaultLanguage: string | null) => {
  const language = parseLanguageToken(defaultLanguage ?? "")?.languageTag ?? "en"
  // Custom languages can hold any text, and people paste this into a shell.
  const source = /^[\w-]+$/.test(language) ? language : `'${language.replaceAll("'", String.raw`'\''`)}'`

  return {
    prompt: agentPrompt(projectId, language),
    file: `src/locales/${language}.json`,
    install: "npm i -g --allow-scripts=@curlydots/cli @curlydots/cli",
    login: "curlydots auth login",
    push: `curlydots translations push --project ${projectId} --repo . --translations-dir src/locales --source ${source} --parser json`,
  }
}

export default firstUpload
