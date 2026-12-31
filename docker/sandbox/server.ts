import { timingSafeEqual } from "node:crypto";
import { handleExecute } from "./execute";
import { jsonResponse } from "./http";
import { handleRepositorySync } from "./repository-sync";

type BunServer = {
    hostname: string;
    port: number;
};

type BunServeOptions = {
    port: number;
    fetch(request: Request): Response | Promise<Response>;
};

type BunRuntime = {
    serve(options: BunServeOptions): BunServer;
};

const bunRuntime = (globalThis as typeof globalThis & { Bun?: BunRuntime }).Bun;
if (bunRuntime === undefined) {
    throw new Error("Bun runtime is required to start the sandbox server");
}

// Without a token, only expose the runner to the app itself: every caller can run code in it.
const authToken = (process.env.SANDBOX_AUTH_TOKEN ?? "").trim();

function isAuthorized(request: Request): boolean {
    const expected = Buffer.from(`Bearer ${authToken}`);
    const received = Buffer.from(request.headers.get("authorization") ?? "");

    return authToken === "" || (received.length === expected.length && timingSafeEqual(received, expected));
}

const server = bunRuntime.serve({
    port: 8080,
    async fetch(request: Request): Promise<Response> {
        if (!isAuthorized(request)) {
            return jsonResponse(401, { error: "Unauthorized" });
        }

        const url = new URL(request.url);

        if (request.method === "POST" && url.pathname === "/execute") {
            return await handleExecute(request);
        }

        if (request.method === "POST" && url.pathname === "/sync-repository") {
            return await handleRepositorySync(request);
        }

        return jsonResponse(404, { error: "Not found" });
    },
});

console.log(`Sandbox runner listening on ${server.hostname}:${server.port}`);
