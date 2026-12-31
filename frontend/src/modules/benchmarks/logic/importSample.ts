type ImportFormat = "json" | "jsonl"

const sampleCases = [
  {
    id: "docs-001:seg-1",
    source_language: "en",
    target_language: "de",
    source: "You do not have permission to edit {document}.",
    references: [
      { text: "Sie haben keine Berechtigung, {document} zu bearbeiten.", provenance: "Professional translator, 2026" },
      "Du hast keine Berechtigung, {document} zu bearbeiten.",
    ],
    domain: "errors",
    split: "test",
    formality: null,
    context: "Error toast in the document editor.",
    code_context: "toast.error(t('documents.no_permission', { document }))",
    metadata: { document: "docs-001", source: "example corpus", license: "CC-BY-4.0" },
  },
  {
    id: "docs-001:seg-2",
    source_language: "de",
    target_language: "en",
    source: "Änderungen wurden gespeichert.",
    references: ["Changes have been saved."],
    domain: "ui",
    split: "dev",
  },
]

const sampleImportJson = JSON.stringify(
  {
    dataset: {
      name: "Example dataset",
      source_url: "https://example.org/corpus",
      license: "CC-BY-4.0",
      provenance: "Sampled from the example corpus.",
    },
    cases: sampleCases,
  },
  null,
  2,
)

const sampleImportJsonl = sampleCases.map((sampleCase) => JSON.stringify(sampleCase)).join("\n")

const sampleFor = (format: ImportFormat): string => (format === "json" ? sampleImportJson : sampleImportJsonl)

const inferImportFormat = (fileName: string): ImportFormat | null => {
  const extension = fileName.split(".").pop()?.toLowerCase() ?? ""

  if (extension === "json") {
    return "json"
  }

  if (extension === "jsonl" || extension === "ndjson") {
    return "jsonl"
  }

  return null
}

const downloadText = (fileName: string, content: string, mimeType: string): void => {
  const url = URL.createObjectURL(new Blob([content], { type: mimeType }))
  const link = document.createElement("a")
  link.href = url
  link.download = fileName
  link.click()
  URL.revokeObjectURL(url)
}

const downloadSample = (format: ImportFormat): void =>
  downloadText(`benchmark-sample.${format}`, sampleFor(format), format === "json" ? "application/json" : "application/x-ndjson")

const downloadJson = (fileName: string, data: unknown): void =>
  downloadText(fileName, JSON.stringify(data, null, 2), "application/json")

export type { ImportFormat }
export { downloadJson, downloadSample, inferImportFormat, sampleFor }
