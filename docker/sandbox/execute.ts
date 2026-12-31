import { randomUUID } from "crypto";
import { mkdir, rm, writeFile } from "fs/promises";
import { join } from "path";

import {
    MAX_BODY_BYTES,
    SANDBOX_ROOT,
    SANDBOX_TIME_LIMIT_SECONDS,
} from "./config";
import { jsonResponse, type ParseResult, readJsonPayload } from "./http";
import { runInSandbox } from "./process";
import { isPlainObject } from "./validation";

type TranslationData = Record<string, string>;

type ExecutePayload = {
    functionBody: string;
    translationData: TranslationData;
    outputLanguage: string;
};

type JsonPrimitive = string | number | boolean | null;
type JsonValue = JsonPrimitive | JsonValue[] | { [key: string]: JsonValue };

function isJsonValue(value: unknown): value is JsonValue {
    if (value === null) {
        return true;
    }

    if (
        typeof value === "string" ||
        typeof value === "number" ||
        typeof value === "boolean"
    ) {
        return true;
    }

    if (Array.isArray(value)) {
        return value.every((item) => isJsonValue(item));
    }

    if (!isPlainObject(value)) {
        return false;
    }

    return Object.values(value).every((item) => isJsonValue(item));
}

function validateTranslationData(data: unknown): data is TranslationData {
    if (!isPlainObject(data)) {
        return false;
    }

    for (const [key, value] of Object.entries(data)) {
        if (typeof key !== "string" || typeof value !== "string") {
            return false;
        }
    }

    return true;
}

function hasImportExport(functionBody: string): boolean {
    return /\b(import|export)\b/.test(functionBody);
}

function parseExecutePayload(payload: unknown): ParseResult<ExecutePayload> {
    if (!isPlainObject(payload)) {
        return {
            ok: false,
            response: jsonResponse(422, { error: "Payload must be an object" }),
        };
    }

    const functionBody = payload.functionBody;
    const translationData = payload.translationData;
    const outputLanguage = payload.outputLanguage;

    if (typeof functionBody !== "string" || functionBody.length === 0) {
        return {
            ok: false,
            response: jsonResponse(422, {
                error: "functionBody must be a non-empty string",
            }),
        };
    }

    if (hasImportExport(functionBody)) {
        return {
            ok: false,
            response: jsonResponse(422, {
                error: "Imports and exports are not allowed",
            }),
        };
    }

    if (!validateTranslationData(translationData)) {
        return {
            ok: false,
            response: jsonResponse(422, {
                error: "translationData must be an object of string values",
            }),
        };
    }

    if (typeof outputLanguage !== "string" || outputLanguage.length === 0) {
        return {
            ok: false,
            response: jsonResponse(422, {
                error: "outputLanguage must be a non-empty string",
            }),
        };
    }

    return {
        ok: true,
        value: { functionBody, translationData, outputLanguage },
    };
}

function parseExecutionOutput(stdout: string): ParseResult<JsonValue> {
    let outputJson: unknown;
    try {
        outputJson = JSON.parse(stdout.trim());
    } catch {
        return {
            ok: false,
            response: jsonResponse(500, {
                error: "Execution returned invalid JSON",
            }),
        };
    }

    if (!isJsonValue(outputJson)) {
        return {
            ok: false,
            response: jsonResponse(500, {
                error: "Execution returned invalid JSON",
            }),
        };
    }

    return { ok: true, value: outputJson };
}

function buildUserScript(
    functionBody: string,
    translationData: TranslationData,
    outputLanguage: string,
): string {
    const inputJson = JSON.stringify({ translationData, outputLanguage });

    return `function execute(translationData: Record<string, string>, outputLanguage: string): unknown {
${functionBody}
}

const input = ${inputJson} as { translationData: Record<string, string>; outputLanguage: string };
const result = execute(input.translationData, input.outputLanguage);

console.log(JSON.stringify(result));
`;
}

export async function handleExecute(request: Request): Promise<Response> {
    const rawPayload = await readJsonPayload(request, MAX_BODY_BYTES);
    if (!rawPayload.ok) {
        return rawPayload.response;
    }

    const parsedPayload = parseExecutePayload(rawPayload.value);
    if (!parsedPayload.ok) {
        return parsedPayload.response;
    }

    const { functionBody, translationData, outputLanguage } =
        parsedPayload.value;

    const requestId = randomUUID();
    const workDir = join(SANDBOX_ROOT, requestId);
    await mkdir(workDir, { recursive: true });

    const scriptPath = join(workDir, "user.ts");
    const script = buildUserScript(
        functionBody,
        translationData,
        outputLanguage,
    );

    try {
        await writeFile(scriptPath, script, "utf8");

        const result = await runInSandbox("/work/user.ts", workDir, {
            timeLimitSeconds: SANDBOX_TIME_LIMIT_SECONDS,
            fileSizeLimitMb: 1,
            maxOutputBytes: MAX_BODY_BYTES,
        });

        if (result.exitCode !== 0) {
            return jsonResponse(500, {
                error: "Execution failed",
                stderr: result.stderr.slice(0, 4096),
            });
        }

        const parsedOutput = parseExecutionOutput(result.stdout);
        if (!parsedOutput.ok) {
            return parsedOutput.response;
        }

        return jsonResponse(200, parsedOutput.value);
    } finally {
        await rm(workDir, { recursive: true, force: true });
    }
}
