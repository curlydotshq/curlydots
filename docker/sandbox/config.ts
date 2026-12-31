function parsePositiveInteger(value: string | undefined): number | null {
    if (typeof value !== "string" || value.trim() === "") {
        return null;
    }

    const parsedValue = Number.parseInt(value, 10);

    if (!Number.isFinite(parsedValue) || parsedValue <= 0) {
        return null;
    }

    return parsedValue;
}

const DEFAULT_MAX_BODY_BYTES = 1024 * 1024;
const DEFAULT_PARSER_MAX_OUTPUT_BYTES = 8 * 1024 * 1024;

export const MAX_BODY_BYTES =
    parsePositiveInteger(process.env.SANDBOX_MAX_BODY_BYTES) ??
    DEFAULT_MAX_BODY_BYTES;
export const SANDBOX_TIME_LIMIT_SECONDS =
    parsePositiveInteger(process.env.SANDBOX_TIME_LIMIT_SECONDS) ?? 5;
export const SANDBOX_RLIMIT_AS_MB =
    parsePositiveInteger(process.env.SANDBOX_RLIMIT_AS_MB) ?? 4096;
export const PARSER_MAX_OUTPUT_BYTES =
    parsePositiveInteger(process.env.SANDBOX_PARSER_MAX_OUTPUT_BYTES) ??
    DEFAULT_PARSER_MAX_OUTPUT_BYTES;
export const PARSER_TIME_LIMIT_SECONDS =
    parsePositiveInteger(process.env.SANDBOX_PARSER_TIME_LIMIT_SECONDS) ?? 15;
export const PARSER_CLONE_TIMEOUT_SECONDS =
    parsePositiveInteger(process.env.SANDBOX_PARSER_CLONE_TIMEOUT_SECONDS) ??
    60;
export const SYNC_CLI_TIMEOUT_SECONDS =
    parsePositiveInteger(process.env.SANDBOX_SYNC_CLI_TIMEOUT_SECONDS) ?? 300;

export const NSJAIL_PATH = "/usr/local/bin/nsjail";
export const SANDBOX_ROOT = "/tmp/sandbox";
export const SANDBOX_PARSER_USER_ID = 10001;
export const SANDBOX_PARSER_GROUP_ID = 10001;
export const SANDBOX_CLI_USER_ID = 10002;
export const SANDBOX_CLI_GROUP_ID = 10002;
export const SANDBOX_PARSER_ADAPTER_PATH = "/app/sandbox-result-parser.ts";
export const REPOSITORY_PARSER_PATH = "/app/repository-parser.ts";
