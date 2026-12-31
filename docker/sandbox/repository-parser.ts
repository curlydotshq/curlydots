import { readdir, readFile, writeFile } from "node:fs/promises";
import { basename, join } from "node:path";
import { pathToFileURL } from "node:url";

type Parser = {
    name: string;
    export(languageDirectory: string): Promise<Map<string, string>>;
    import(
        languageDirectory: string,
        translations: Map<string, string>,
    ): Promise<unknown>;
};

type ParserConfig = { type: "node-module" } | { type: "file"; path: string };

type RepositoryParserConfig = {
    parser: ParserConfig;
    translationsDirectory: string;
    sourceLanguage: string;
};

function flattenObject(
    value: Record<string, unknown>,
    prefix = "",
): Map<string, string> {
    const translations = new Map<string, string>();

    for (const [key, entry] of Object.entries(value)) {
        const translationKey = prefix === "" ? key : `${prefix}.${key}`;

        if (typeof entry === "string") {
            translations.set(translationKey, entry);
        } else if (
            typeof entry === "object" &&
            entry !== null &&
            !Array.isArray(entry)
        ) {
            for (const [nestedKey, nestedValue] of flattenObject(
                entry as Record<string, unknown>,
                translationKey,
            )) {
                translations.set(nestedKey, nestedValue);
            }
        }
    }

    return translations;
}

async function parseNodeModuleTranslations(
    languageDirectory: string,
): Promise<Map<string, string>> {
    const translations = new Map<string, string>();
    const filenames = (await readdir(languageDirectory))
        .filter(
            (filename) => filename.endsWith(".js") && filename !== "index.js",
        )
        .sort();

    for (const filename of filenames) {
        const filePath = join(languageDirectory, filename);
        const content = await readFile(filePath, "utf8");
        const moduleContainer: { exports: Record<string, unknown> } = {
            exports: {},
        };
        const evaluate = new Function("module", "exports", content);
        evaluate(moduleContainer, moduleContainer.exports);

        const moduleName = basename(filename, ".js");
        for (const [key, value] of flattenObject(
            moduleContainer.exports,
            moduleName,
        )) {
            translations.set(key, value);
        }
    }

    return translations;
}

function isParser(value: unknown): value is Parser {
    if (typeof value !== "object" || value === null) {
        return false;
    }

    const candidate = value as Record<string, unknown>;
    return (
        typeof candidate.name === "string" &&
        candidate.name !== "" &&
        typeof candidate.export === "function" &&
        typeof candidate.import === "function"
    );
}

async function loadCustomParser(parserPath: string): Promise<Parser> {
    const moduleExports = (await import(
        pathToFileURL(join("/repo", parserPath)).href
    )) as {
        default?: unknown;
        parser?: unknown;
    };
    const parser = moduleExports.default ?? moduleExports.parser;

    if (!isParser(parser)) {
        throw new Error(
            "Custom parser must export a parser with name/export/import functions.",
        );
    }

    return parser;
}

const config = JSON.parse(
    await readFile("/work/parser-config.json", "utf8"),
) as RepositoryParserConfig;
const languageDirectory = join(
    "/repo",
    config.translationsDirectory,
    config.sourceLanguage,
);
const translations =
    config.parser.type === "node-module"
        ? await parseNodeModuleTranslations(languageDirectory)
        : await (
              await loadCustomParser(config.parser.path)
          ).export(languageDirectory);

if (!(translations instanceof Map)) {
    throw new Error("Translation parser export must return a Map.");
}

const entries: Array<{ key: string; value: string }> = [];
const seenKeys = new Set<string>();
for (const [key, value] of translations) {
    if (typeof key !== "string" || key === "" || typeof value !== "string") {
        throw new Error(
            "Translation parser export must contain non-empty string keys and string values.",
        );
    }

    if (seenKeys.has(key)) {
        throw new Error(
            `Translation parser export contains duplicate key: ${key}`,
        );
    }

    seenKeys.add(key);
    entries.push({ key, value });
}

entries.sort((left, right) => left.key.localeCompare(right.key));
await writeFile("/work/result.json", JSON.stringify(entries), "utf8");
