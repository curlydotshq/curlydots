import { spawn } from "child_process";
import { existsSync } from "fs";

import {
    NSJAIL_PATH,
    SANDBOX_PARSER_GROUP_ID,
    SANDBOX_PARSER_USER_ID,
    SANDBOX_RLIMIT_AS_MB,
} from "./config";

type ProcessRunResult = {
    stdout: string;
    stderr: string;
    exitCode: number | null;
};

type ProcessRunOptions = {
    env: NodeJS.ProcessEnv;
    stdin: string | undefined;
    timeoutMs: number;
    timeoutMessage: string;
    cwd?: string;
    killProcessGroupOnTimeout?: boolean;
};

type SandboxRunResult = {
    stdout: string;
    stderr: string;
    exitCode: number | null;
};

type SandboxRunOptions = {
    timeLimitSeconds: number;
    fileSizeLimitMb: number;
    maxOutputBytes: number;
    readOnlyMounts?: Array<{ source: string; destination: string }>;
};

export async function runInSandbox(
    scriptPath: string,
    workDir: string,
    options: SandboxRunOptions,
): Promise<SandboxRunResult> {
    return await new Promise<SandboxRunResult>((resolve) => {
        const args = [
            "--mode",
            "o",
            "--hostname",
            "sandbox",
            "--disable_clone_newuser",
            "--time_limit",
            options.timeLimitSeconds.toString(),
            "--rlimit_as",
            SANDBOX_RLIMIT_AS_MB.toString(),
            "--rlimit_cpu",
            "2",
            "--rlimit_fsize",
            options.fileSizeLimitMb.toString(),
            "--rlimit_nofile",
            "64",
            "--rlimit_nproc",
            "32",
            "--user",
            SANDBOX_PARSER_USER_ID.toString(),
            "--group",
            SANDBOX_PARSER_GROUP_ID.toString(),
            "--cwd",
            "/work",
            "--bindmount_ro",
            "/bin",
            "--bindmount_ro",
            "/lib",
            // ARM systems have no /lib64
            ...(existsSync("/lib64") ? ["--bindmount_ro", "/lib64"] : []),
            "--bindmount_ro",
            "/usr",
            "--bindmount_ro",
            "/etc",
            "--bindmount_ro",
            "/dev",
            "--tmpfsmount",
            "/tmp",
            "--bindmount",
            `${workDir}:/work`,
        ];

        for (const mount of options.readOnlyMounts ?? []) {
            args.push("--bindmount_ro", `${mount.source}:${mount.destination}`);
        }

        args.push(
            "--env",
            "HOME=/tmp",
            "--env",
            "TMPDIR=/tmp",
            "--",
            "/usr/local/bin/bun",
            "run",
            scriptPath,
        );

        let stdout = "";
        let stderr = "";
        let outputBytes = 0;
        let didResolve = false;

        const resolveOnce = (result: SandboxRunResult): void => {
            if (didResolve) {
                return;
            }

            didResolve = true;
            resolve(result);
        };

        let child: ReturnType<typeof spawn>;
        try {
            child = spawn(NSJAIL_PATH, args, {
                cwd: workDir,
                stdio: ["ignore", "pipe", "pipe"],
            });
        } catch (error) {
            const message =
                error instanceof Error ? error.message : "Unknown spawn error";
            resolveOnce({
                stdout,
                stderr: `Failed to start sandbox process: ${message}`,
                exitCode: null,
            });
            return;
        }

        const stdoutStream = child.stdout;
        const stderrStream = child.stderr;

        if (stdoutStream === null || stderrStream === null) {
            resolveOnce({
                stdout,
                stderr: "Failed to capture sandbox process output",
                exitCode: null,
            });
            return;
        }

        stdoutStream.on("data", (chunk: Buffer | string) => {
            const value = chunk.toString();
            outputBytes += Buffer.byteLength(value, "utf8");
            if (outputBytes > options.maxOutputBytes) {
                child.kill("SIGKILL");
                resolveOnce({
                    stdout,
                    stderr: `Sandbox output exceeded ${options.maxOutputBytes} bytes.`,
                    exitCode: null,
                });
                return;
            }

            stdout += value;
        });

        stderrStream.on("data", (chunk: Buffer | string) => {
            const value = chunk.toString();
            outputBytes += Buffer.byteLength(value, "utf8");
            if (outputBytes > options.maxOutputBytes) {
                child.kill("SIGKILL");
                resolveOnce({
                    stdout,
                    stderr: `Sandbox output exceeded ${options.maxOutputBytes} bytes.`,
                    exitCode: null,
                });
                return;
            }

            stderr += value;
        });

        child.on("error", (error: Error) => {
            const message = `Failed to start sandbox process: ${error.message}`;
            const combinedStderr =
                stderr.length > 0 ? `${stderr}\n${message}` : message;

            resolveOnce({ stdout, stderr: combinedStderr, exitCode: null });
        });

        child.on("close", (code: number | null) => {
            resolveOnce({ stdout, stderr, exitCode: code });
        });
    });
}

export async function runProcess(
    command: string,
    args: string[],
    options: ProcessRunOptions,
): Promise<ProcessRunResult> {
    return await new Promise<ProcessRunResult>((resolve) => {
        let stdout = "";
        let stderr = "";
        let didResolve = false;
        let timeoutHandle: ReturnType<typeof setTimeout> | undefined;
        let processTimeoutMessage: string | null = null;

        const resolveOnce = (result: ProcessRunResult): void => {
            if (didResolve) {
                return;
            }

            didResolve = true;
            if (timeoutHandle !== undefined) {
                clearTimeout(timeoutHandle);
            }
            resolve(result);
        };

        let child: ReturnType<typeof spawn>;
        try {
            child = spawn(command, args, {
                stdio: ["pipe", "pipe", "pipe"],
                env: options.env,
                cwd: options.cwd,
                detached: options.killProcessGroupOnTimeout === true,
            });
        } catch (error) {
            const message =
                error instanceof Error ? error.message : "Unknown spawn error";
            resolveOnce({
                stdout,
                stderr: `Failed to start process: ${message}`,
                exitCode: null,
            });
            return;
        }

        const stdoutStream = child.stdout;
        const stderrStream = child.stderr;
        const stdinStream = child.stdin;

        if (
            stdoutStream === null ||
            stderrStream === null ||
            stdinStream === null
        ) {
            child.kill("SIGKILL");
            resolveOnce({
                stdout,
                stderr: "Failed to capture process streams",
                exitCode: null,
            });
            return;
        }

        const timeoutMs = options.timeoutMs;
        timeoutHandle = setTimeout(() => {
            processTimeoutMessage = options.timeoutMessage;

            try {
                if (
                    options.killProcessGroupOnTimeout === true &&
                    child.pid !== undefined
                ) {
                    process.kill(-child.pid, "SIGKILL");
                } else {
                    child.kill("SIGKILL");
                }
            } catch {
                child.kill("SIGKILL");
            }
        }, timeoutMs);

        stdoutStream.on("data", (chunk: Buffer | string) => {
            stdout += chunk.toString();
        });

        stderrStream.on("data", (chunk: Buffer | string) => {
            stderr += chunk.toString();
        });

        child.on("error", (error: Error) => {
            const message = `Failed to start process: ${error.message}`;
            const combinedStderr =
                stderr.length > 0 ? `${stderr}\n${message}` : message;
            resolveOnce({ stdout, stderr: combinedStderr, exitCode: null });
        });

        child.on("close", (code: number | null) => {
            const combinedStderr =
                processTimeoutMessage === null
                    ? stderr
                    : stderr.length > 0
                      ? `${stderr}\n${processTimeoutMessage}`
                      : processTimeoutMessage;

            resolveOnce({ stdout, stderr: combinedStderr, exitCode: code });
        });

        if (typeof options.stdin === "string") {
            stdinStream.write(options.stdin);
        }

        stdinStream.end();
    });
}
