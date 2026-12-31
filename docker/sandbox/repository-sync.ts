import { randomUUID } from "crypto";
import {
    chmod,
    chown,
    copyFile,
    lstat,
    mkdir,
    readdir,
    readFile,
    rm,
    writeFile,
} from "fs/promises";
import { join } from "path";

import {
    MAX_BODY_BYTES,
    PARSER_CLONE_TIMEOUT_SECONDS,
    PARSER_MAX_OUTPUT_BYTES,
    PARSER_TIME_LIMIT_SECONDS,
    REPOSITORY_PARSER_PATH,
    SANDBOX_CLI_GROUP_ID,
    SANDBOX_CLI_USER_ID,
    SANDBOX_PARSER_ADAPTER_PATH,
    SANDBOX_PARSER_GROUP_ID,
    SANDBOX_PARSER_USER_ID,
    SANDBOX_ROOT,
    SYNC_CLI_TIMEOUT_SECONDS,
} from "./config";
import {
    jsonResponse,
    type ParseResult,
    readJsonPayload,
    sanitizeErrorMessage,
} from "./http";
import { runInSandbox, runProcess } from "./process";
import {
    isHttpUrl,
    isPlainObject,
    isSafeGitBranch,
    isSafePathSegment,
    isSafeRelativeFilename,
} from "./validation";

type RepositoryParser =
    | { type: "node-module" }
    | { type: "file"; path: string };

type RepositoryParserPayload = {
    repository: string;
    baseBranch: string;
    accessToken: string;
    team: string;
    project: string;
    apiUrl: string;
    apiToken: string;
    parser: RepositoryParser;
    translationsDirectory: string;
    sourceLanguage: string;
    idempotencyKey: string | null;
    extensions: string;
};

type TranslationEntry = {
    key: string;
    value: string;
};

function parseRepositorySyncPayload(
    payload: unknown,
): ParseResult<RepositoryParserPayload> {
    if (!isPlainObject(payload)) {
        return {
            ok: false,
            response: jsonResponse(422, { error: "Payload must be an object" }),
        };
    }

    const repository = payload.repository;
    const baseBranch = payload.baseBranch;
    const accessToken = payload.accessToken;
    const team = payload.team;
    const project = payload.project;
    const apiUrl = payload.apiUrl;
    const apiToken = payload.apiToken;
    const parser = payload.parser;
    const translationsDirectory = payload.translationsDirectory;
    const sourceLanguage = payload.sourceLanguage;
    const idempotencyKey = payload.idempotencyKey;
    const extensions = payload.extensions;

    if (
        typeof repository !== "string" ||
        !/^[A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+$/.test(repository)
    ) {
        return {
            ok: false,
            response: jsonResponse(422, {
                error: "repository must use owner/repo format",
            }),
        };
    }

    if (typeof baseBranch !== "string" || !isSafeGitBranch(baseBranch)) {
        return {
            ok: false,
            response: jsonResponse(422, {
                error: "baseBranch must be a valid Git branch name",
            }),
        };
    }

    if (typeof accessToken !== "string" || accessToken.trim() === "") {
        return {
            ok: false,
            response: jsonResponse(422, {
                error: "accessToken must be a non-empty string",
            }),
        };
    }

    if (typeof team !== "string" || team.trim() === "") {
        return {
            ok: false,
            response: jsonResponse(422, {
                error: "team must be a non-empty string",
            }),
        };
    }

    if (typeof project !== "string" || project.trim() === "") {
        return {
            ok: false,
            response: jsonResponse(422, {
                error: "project must be a non-empty string",
            }),
        };
    }

    if (typeof apiUrl !== "string" || !isHttpUrl(apiUrl)) {
        return {
            ok: false,
            response: jsonResponse(422, {
                error: "apiUrl must be a valid HTTP URL",
            }),
        };
    }

    if (typeof apiToken !== "string" || apiToken.trim() === "") {
        return {
            ok: false,
            response: jsonResponse(422, {
                error: "apiToken must be a non-empty string",
            }),
        };
    }

    if (
        !isPlainObject(parser) ||
        (parser.type !== "node-module" && parser.type !== "file")
    ) {
        return {
            ok: false,
            response: jsonResponse(422, {
                error: "parser.type must be node-module or file",
            }),
        };
    }

    let validatedParser: RepositoryParser;
    if (parser.type === "file") {
        if (
            typeof parser.path !== "string" ||
            !isSafeRelativeFilename(parser.path)
        ) {
            return {
                ok: false,
                response: jsonResponse(422, {
                    error: "parser.path must be a safe relative path",
                }),
            };
        }

        validatedParser = { type: "file", path: parser.path };
    } else {
        validatedParser = { type: "node-module" };
    }

    if (
        typeof translationsDirectory !== "string" ||
        !isSafeRelativeFilename(translationsDirectory)
    ) {
        return {
            ok: false,
            response: jsonResponse(422, {
                error: "translationsDirectory must be a safe relative path",
            }),
        };
    }

    if (
        typeof sourceLanguage !== "string" ||
        !isSafePathSegment(sourceLanguage)
    ) {
        return {
            ok: false,
            response: jsonResponse(422, {
                error: "sourceLanguage must be a safe path segment",
            }),
        };
    }

    if (idempotencyKey !== null && typeof idempotencyKey !== "string") {
        return {
            ok: false,
            response: jsonResponse(422, {
                error: "idempotencyKey must be null or a string",
            }),
        };
    }

    if (typeof extensions !== "string") {
        return {
            ok: false,
            response: jsonResponse(422, {
                error: "extensions must be a string",
            }),
        };
    }

    return {
        ok: true,
        value: {
            repository,
            baseBranch,
            accessToken,
            team: team.trim(),
            project: project.trim(),
            apiUrl,
            apiToken,
            parser: validatedParser,
            translationsDirectory,
            sourceLanguage,
            idempotencyKey:
                idempotencyKey === null || idempotencyKey.trim() === ""
                    ? null
                    : idempotencyKey.trim(),
            extensions: extensions.trim(),
        },
    };
}

function parseTranslationEntries(
    payload: unknown,
): ParseResult<TranslationEntry[]> {
    if (!Array.isArray(payload)) {
        return {
            ok: false,
            response: jsonResponse(500, {
                error: "Translation parser returned invalid JSON",
            }),
        };
    }

    const entries: TranslationEntry[] = [];
    const seenKeys = new Set<string>();
    for (const [index, entry] of payload.entries()) {
        if (
            !isPlainObject(entry) ||
            typeof entry.key !== "string" ||
            entry.key === "" ||
            typeof entry.value !== "string"
        ) {
            return {
                ok: false,
                response: jsonResponse(500, {
                    error: `Translation parser returned invalid entry at index ${index}`,
                }),
            };
        }

        if (seenKeys.has(entry.key)) {
            return {
                ok: false,
                response: jsonResponse(500, {
                    error: `Translation parser returned duplicate key: ${entry.key}`,
                }),
            };
        }

        seenKeys.add(entry.key);
        entries.push({ key: entry.key, value: entry.value });
    }

    return { ok: true, value: entries };
}

async function cloneRepository(
    payload: RepositoryParserPayload,
    requestDirectory: string,
    repositoryDirectory: string,
): Promise<void> {
    const askPassPath = join(requestDirectory, "git-askpass.sh");
    await writeFile(
        askPassPath,
        `#!/bin/sh
case "$1" in
  *Username*) printf '%s\\n' "x-access-token" ;;
  *) printf '%s\\n' "$GITHUB_TOKEN" ;;
esac
`,
        "utf8",
    );
    await chmod(askPassPath, 0o700);

    const result = await runProcess(
        "git",
        [
            "-c",
            "credential.helper=",
            "clone",
            "--quiet",
            "--depth",
            "1",
            "--single-branch",
            "--no-tags",
            "--branch",
            payload.baseBranch,
            "--template=",
            "--",
            `https://github.com/${payload.repository}.git`,
            repositoryDirectory,
        ],
        {
            env: {
                PATH: process.env.PATH ?? "/usr/local/bin:/usr/bin:/bin",
                HOME: requestDirectory,
                XDG_CONFIG_HOME: requestDirectory,
                GIT_ASKPASS: askPassPath,
                GIT_CONFIG_GLOBAL: "/dev/null",
                GIT_CONFIG_NOSYSTEM: "1",
                GIT_LFS_SKIP_SMUDGE: "1",
                GIT_TERMINAL_PROMPT: "0",
                GITHUB_TOKEN: payload.accessToken,
            },
            stdin: undefined,
            timeoutMs: PARSER_CLONE_TIMEOUT_SECONDS * 1000,
            timeoutMessage: `Repository clone timed out after ${PARSER_CLONE_TIMEOUT_SECONDS} seconds.`,
            killProcessGroupOnTimeout: true,
        },
    );

    if (result.exitCode !== 0) {
        const message =
            result.stderr.trim() !== ""
                ? result.stderr.trim()
                : `git clone failed with exit code ${result.exitCode ?? "null"}`;

        throw new Error(message);
    }
}

async function validateRepositoryCheckout(
    repositoryDirectory: string,
    payload: RepositoryParserPayload,
): Promise<void> {
    const repositoryFiles = new Set<string>();

    const visitDirectory = async (
        directory: string,
        relativeDirectory: string,
    ): Promise<void> => {
        const entries = await readdir(directory, { withFileTypes: true });

        for (const entry of entries) {
            const relativePath =
                relativeDirectory === ""
                    ? entry.name
                    : `${relativeDirectory}/${entry.name}`;
            const absolutePath = join(directory, entry.name);
            const fileInformation = await lstat(absolutePath);

            if (fileInformation.isSymbolicLink()) {
                throw new Error(
                    `Repository symlinks are not supported by the translation parser sandbox: ${relativePath}`,
                );
            }

            if (fileInformation.isDirectory()) {
                await visitDirectory(absolutePath, relativePath);
                continue;
            }

            if (!fileInformation.isFile()) {
                throw new Error(
                    `Repository contains an unsupported file type: ${relativePath}`,
                );
            }

            repositoryFiles.add(relativePath);
        }
    };

    await visitDirectory(repositoryDirectory, "");

    if (
        payload.parser.type === "file" &&
        !repositoryFiles.has(payload.parser.path)
    ) {
        throw new Error(
            `Parser file does not exist inside the repository checkout: ${payload.parser.path}`,
        );
    }

    const languageDirectory = join(
        repositoryDirectory,
        payload.translationsDirectory,
        payload.sourceLanguage,
    );
    const languageDirectoryInformation = await lstat(languageDirectory).catch(
        () => null,
    );
    if (
        languageDirectoryInformation === null ||
        !languageDirectoryInformation.isDirectory()
    ) {
        throw new Error(
            "Source language directory does not exist inside the repository checkout.",
        );
    }
}

function buildTranslationSyncCliArguments(
    payload: RepositoryParserPayload,
    repositoryDirectory: string,
): string[] {
    const argumentsList = [
        "translations",
        "sync",
        "--team",
        payload.team,
        "--project",
        payload.project,
        "--repo",
        repositoryDirectory,
        "--translations-dir",
        payload.translationsDirectory,
        "--source",
        payload.sourceLanguage,
        "--api-host",
        payload.apiUrl,
        "--parser-file",
        SANDBOX_PARSER_ADAPTER_PATH,
    ];

    if (payload.idempotencyKey !== null) {
        argumentsList.push("--idempotency-key", payload.idempotencyKey);
    }

    if (payload.extensions !== "") {
        argumentsList.push("--extensions", payload.extensions);
    }

    return argumentsList;
}

async function runTranslationSyncCli(
    payload: RepositoryParserPayload,
    cliRuntimeDirectory: string,
    repositoryDirectory: string,
    parserResultPath: string,
): Promise<void> {
    const result = await runProcess(
        "/usr/bin/setpriv",
        [
            `--reuid=${SANDBOX_CLI_USER_ID}`,
            `--regid=${SANDBOX_CLI_GROUP_ID}`,
            "--clear-groups",
            "--",
            "curlydots",
            ...buildTranslationSyncCliArguments(payload, repositoryDirectory),
        ],
        {
            env: {
                PATH: process.env.PATH ?? "/usr/local/bin:/usr/bin:/bin",
                HOME: cliRuntimeDirectory,
                XDG_CONFIG_HOME: cliRuntimeDirectory,
                XDG_DATA_HOME: cliRuntimeDirectory,
                XDG_RUNTIME_DIR: cliRuntimeDirectory,
                CURLYDOTS_TOKEN: payload.apiToken,
                CURLYDOTS_API_URL: payload.apiUrl,
                CURLYDOTS_SANDBOX_PARSER_RESULT_PATH: parserResultPath,
            },
            stdin: undefined,
            timeoutMs: SYNC_CLI_TIMEOUT_SECONDS * 1000,
            timeoutMessage: `Translation sync CLI timed out after ${SYNC_CLI_TIMEOUT_SECONDS} seconds.`,
            cwd: cliRuntimeDirectory,
            killProcessGroupOnTimeout: true,
        },
    );

    if (result.exitCode !== 0) {
        const message =
            result.stderr.trim() !== ""
                ? result.stderr.trim()
                : result.stdout.trim() !== ""
                  ? result.stdout.trim()
                  : `Translation sync CLI failed with exit code ${result.exitCode ?? "null"}`;

        throw new Error(message);
    }
}

function sanitizeSyncError(
    message: string,
    payload: RepositoryParserPayload,
): string {
    return sanitizeErrorMessage(
        sanitizeErrorMessage(message, payload.accessToken),
        payload.apiToken,
    );
}

export async function handleRepositorySync(
    request: Request,
): Promise<Response> {
    const rawPayload = await readJsonPayload(request, MAX_BODY_BYTES);
    if (!rawPayload.ok) {
        return rawPayload.response;
    }

    const parsedPayload = parseRepositorySyncPayload(rawPayload.value);
    if (!parsedPayload.ok) {
        return parsedPayload.response;
    }

    const requestDirectory = join(SANDBOX_ROOT, randomUUID());
    const workDirectory = join(requestDirectory, "work");
    const repositoryDirectory = join(requestDirectory, "repository");
    const cliRuntimeDirectory = join(requestDirectory, "cli-runtime");
    await mkdir(workDirectory, { recursive: true });
    await chown(
        workDirectory,
        SANDBOX_PARSER_USER_ID,
        SANDBOX_PARSER_GROUP_ID,
    );

    try {
        await cloneRepository(
            parsedPayload.value,
            requestDirectory,
            repositoryDirectory,
        );
        await rm(join(repositoryDirectory, ".git"), {
            recursive: true,
            force: true,
        });
        await validateRepositoryCheckout(
            repositoryDirectory,
            parsedPayload.value,
        );

        const scriptPath = join(workDirectory, "parser.ts");
        await copyFile(REPOSITORY_PARSER_PATH, scriptPath);
        await writeFile(
            join(workDirectory, "parser-config.json"),
            JSON.stringify({
                parser: parsedPayload.value.parser,
                translationsDirectory:
                    parsedPayload.value.translationsDirectory,
                sourceLanguage: parsedPayload.value.sourceLanguage,
            }),
            "utf8",
        );

        const result = await runInSandbox("/work/parser.ts", workDirectory, {
            timeLimitSeconds: PARSER_TIME_LIMIT_SECONDS,
            fileSizeLimitMb: Math.max(
                1,
                Math.ceil(PARSER_MAX_OUTPUT_BYTES / (1024 * 1024)),
            ),
            maxOutputBytes: PARSER_MAX_OUTPUT_BYTES,
            readOnlyMounts: [
                { source: repositoryDirectory, destination: "/repo" },
            ],
        });

        if (result.exitCode !== 0) {
            return jsonResponse(500, {
                error: "Translation parser failed",
                stderr: sanitizeSyncError(
                    result.stderr,
                    parsedPayload.value,
                ).slice(0, 4096),
            });
        }

        const resultPath = join(workDirectory, "result.json");
        const resultInformation = await lstat(resultPath).catch(() => null);
        if (resultInformation === null || !resultInformation.isFile()) {
            return jsonResponse(500, {
                error: "Translation parser did not produce a regular result file",
            });
        }

        let resultJson: string;
        try {
            resultJson = await readFile(resultPath, "utf8");
        } catch {
            return jsonResponse(500, {
                error: "Translation parser did not produce a result",
            });
        }

        if (Buffer.byteLength(resultJson, "utf8") > PARSER_MAX_OUTPUT_BYTES) {
            return jsonResponse(500, {
                error: "Translation parser result is too large",
            });
        }

        let resultPayload: unknown;
        try {
            resultPayload = JSON.parse(resultJson);
        } catch {
            return jsonResponse(500, {
                error: "Translation parser returned invalid JSON",
            });
        }

        const translations = parseTranslationEntries(resultPayload);
        if (!translations.ok) {
            return translations.response;
        }

        await mkdir(cliRuntimeDirectory, { mode: 0o700 });
        const cliParserResultPath = join(
            cliRuntimeDirectory,
            "parser-result.json",
        );
        await writeFile(
            cliParserResultPath,
            JSON.stringify(translations.value),
            { encoding: "utf8", mode: 0o400 },
        );
        await chown(
            cliParserResultPath,
            SANDBOX_CLI_USER_ID,
            SANDBOX_CLI_GROUP_ID,
        );
        await chown(
            cliRuntimeDirectory,
            SANDBOX_CLI_USER_ID,
            SANDBOX_CLI_GROUP_ID,
        );
        await runTranslationSyncCli(
            parsedPayload.value,
            cliRuntimeDirectory,
            repositoryDirectory,
            cliParserResultPath,
        );

        return jsonResponse(200, {
            status: "completed",
            translationsCount: translations.value.length,
        });
    } catch (error) {
        const message =
            error instanceof Error
                ? error.message
                : "Unknown repository sync error";

        return jsonResponse(500, {
            error: sanitizeSyncError(message, parsedPayload.value),
        });
    } finally {
        await rm(requestDirectory, { recursive: true, force: true });
    }
}
