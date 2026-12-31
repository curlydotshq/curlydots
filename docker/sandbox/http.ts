export type ParseResult<T> =
    | { ok: true; value: T }
    | { ok: false; response: Response };

export function jsonResponse(status: number, payload: unknown): Response {
    return new Response(JSON.stringify(payload), {
        status,
        headers: { "content-type": "application/json" },
    });
}

export function sanitizeErrorMessage(message: string, secret: string): string {
    if (secret.trim() === "") {
        return message;
    }

    return message.split(secret).join("[REDACTED]");
}

export async function readJsonPayload(
    request: Request,
    maxBodyBytes: number,
): Promise<ParseResult<unknown>> {
    const contentLength = request.headers.get("content-length");
    if (contentLength && Number(contentLength) > maxBodyBytes) {
        return {
            ok: false,
            response: jsonResponse(413, {
                error: `Request body too large (max ${maxBodyBytes} bytes)`,
            }),
        };
    }

    const chunks: Uint8Array[] = [];
    let bodyBytes = 0;
    const reader = request.body?.getReader();

    if (reader !== undefined) {
        while (true) {
            const { done, value } = await reader.read();
            if (done) {
                break;
            }

            bodyBytes += value.byteLength;
            if (bodyBytes > maxBodyBytes) {
                await reader.cancel();

                return {
                    ok: false,
                    response: jsonResponse(413, {
                        error: `Request body too large (max ${maxBodyBytes} bytes)`,
                    }),
                };
            }

            chunks.push(value);
        }
    }

    const body = Buffer.concat(chunks, bodyBytes);

    try {
        return {
            ok: true,
            value: JSON.parse(body.toString("utf8")) as unknown,
        };
    } catch {
        return {
            ok: false,
            response: jsonResponse(400, { error: "Invalid JSON" }),
        };
    }
}
