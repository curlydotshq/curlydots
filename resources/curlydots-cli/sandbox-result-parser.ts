import { readFile } from "node:fs/promises";

type ParserImportResult = {
  filesCreated: number;
  filesModified: number;
  keysWritten: number;
};

type TranslationEntry = {
  key: string;
  value: string;
};

const parser = {
  name: "sandbox-result",

  async export(): Promise<Map<string, string>> {
    const resultPath = process.env.CURLYDOTS_SANDBOX_PARSER_RESULT_PATH;
    if (!resultPath) {
      throw new Error("CURLYDOTS_SANDBOX_PARSER_RESULT_PATH is not configured.");
    }

    const payload = JSON.parse(await readFile(resultPath, "utf8")) as unknown;
    if (!Array.isArray(payload)) {
      throw new Error("Sandbox parser result must be an array.");
    }

    const translations = new Map<string, string>();
    for (const [index, entry] of payload.entries()) {
      if (
        typeof entry !== "object" ||
        entry === null ||
        typeof (entry as TranslationEntry).key !== "string" ||
        typeof (entry as TranslationEntry).value !== "string"
      ) {
        throw new Error(`Sandbox parser result entry ${index} is invalid.`);
      }

      const translationEntry = entry as TranslationEntry;
      if (translations.has(translationEntry.key)) {
        throw new Error(`Sandbox parser result contains duplicate key: ${translationEntry.key}`);
      }

      translations.set(translationEntry.key, translationEntry.value);
    }

    return translations;
  },

  async import(): Promise<ParserImportResult> {
    throw new Error("The sandbox result parser does not support imports.");
  },
};

export default parser;
