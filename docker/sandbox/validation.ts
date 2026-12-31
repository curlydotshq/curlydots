export function isPlainObject(
    value: unknown,
): value is Record<string, unknown> {
    if (value === null || typeof value !== "object") {
        return false;
    }

    return Object.getPrototypeOf(value) === Object.prototype;
}

export function isSafeRelativeFilename(filename: string): boolean {
    if (filename.includes("\0") || filename !== filename.trim()) {
        return false;
    }

    const normalized = filename.replace(/\\/g, "/");
    if (
        normalized === "" ||
        normalized.startsWith("/") ||
        /^[A-Za-z]:\//.test(normalized)
    ) {
        return false;
    }

    const segments = normalized.split("/");
    for (const segment of segments) {
        if (segment === "" || segment === "." || segment === "..") {
            return false;
        }
    }

    return true;
}

export function isSafePathSegment(value: string): boolean {
    return (
        value.trim() !== "" &&
        value === value.trim() &&
        !value.includes("\0") &&
        !value.includes("/") &&
        !value.includes("\\") &&
        value !== "." &&
        value !== ".."
    );
}

export function isSafeGitBranch(value: string): boolean {
    return (
        value !== "" &&
        value === value.trim() &&
        !value.startsWith("-") &&
        !value.startsWith("/") &&
        !value.endsWith("/") &&
        !value.endsWith(".") &&
        !value.endsWith(".lock") &&
        !value.includes("..") &&
        !value.includes("//") &&
        !value.includes("@{") &&
        !/[\x00-\x20\x7f~^:?*[\]\\]/.test(value)
    );
}

export function isHttpUrl(value: string): boolean {
    try {
        const url = new URL(value);

        return (
            (url.protocol === "http:" || url.protocol === "https:") &&
            url.username === "" &&
            url.password === ""
        );
    } catch {
        return false;
    }
}
