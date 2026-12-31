import assert from "node:assert/strict"
import { createHash } from "node:crypto"
import { execFileSync, spawnSync } from "node:child_process"
import { fileURLToPath } from "node:url"
import { readFileSync } from "node:fs"
import { test } from "node:test"

await test("empty state illustrations share a square RGBA canvas", () => {
  const names = ["empty-projects", "empty-teams", "empty-keys", "empty-search", "empty-activity"]
  for (const name of names) {
    const png = readFileSync(new URL(`../public/img/droid/${name}.png`, import.meta.url))
    assert.equal(png.toString("ascii", 1, 4), "PNG", name)
    assert.equal(png.readUInt32BE(16), 480, name)
    assert.equal(png.readUInt32BE(20), 480, name)
    assert.equal(png[25], 6, name)
  }
})

const assetPath = (name) => fileURLToPath(new URL(`../public/img/droid/auth-${name}`, import.meta.url))
const authAsset = (name) => readFileSync(assetPath(name))

await test("idle and reduced-motion poses are distinct 1100×880 lossless WebPs with alpha", () => {
  const idle = authAsset("idle.webp")
  const wave = authAsset("wave-static.webp")
  assert.notDeepEqual(idle, wave)
  for (const pose of [idle, wave]) {
    assert.equal(pose.toString("ascii", 8, 16), "WEBPVP8L")
    assert.equal(pose[20], 0x2F)
    // VP8L stores width and height minus one in consecutive 14-bit fields.
    const header = pose.readUInt32LE(21)
    assert.equal((header & 0x3F_FF) + 1, 1100)
    assert.equal(((header >>> 14) & 0x3F_FF) + 1, 880)
    assert.equal((header >>> 28) & 1, 1)
  }
})

for (const [reaction, frames] of [["idle", 60], ["wave", 126], ["error", 87]]) {
  void test(`the ${reaction} WebM carries Retina VP9 with AlphaMode enabled`, () => {
    const header = authAsset(`${reaction}.webm`).subarray(0, 1024)
    assert.equal(header.readUInt32BE(), 0x1A_45_DF_A3)
    assert.ok(header.includes("webm"))
    assert.ok(header.includes("V_VP9"))
    assert.ok(header.includes(Buffer.from([0x53, 0xC0, 0x81, 1])))
    assert.ok(header.includes(Buffer.from([0xB0, 0x82, 0x04, 0x4C])))
    assert.ok(header.includes(Buffer.from([0xBA, 0x82, 0x03, 0x70])))
  })

  void test(`the Safari ${reaction} has ${frames} Retina HEVC samples at 30 fps`, () => {
    const movie = authAsset(`${reaction}.mov`)
    assert.equal(movie.toString("ascii", 4, 8), "ftyp")
    const entry = movie.indexOf("hvc1")
    assert.ok(entry > 0)
    assert.equal(movie.readUInt16BE(entry + 28), 1100)
    assert.equal(movie.readUInt16BE(entry + 30), 880)
    const sizes = movie.indexOf("stsz")
    assert.ok(sizes > 0)
    assert.equal(movie.readUInt32BE(sizes + 12), frames)
    const timing = movie.indexOf("stts")
    const media = movie.indexOf("mdhd")
    assert.ok(timing > 0 && media > 0)
    assert.equal(movie.readUInt32BE(timing + 12), frames)
    assert.equal(movie.readUInt32BE(media + 16), 30 * movie.readUInt32BE(timing + 16))
  })
}

const hasDecoder = spawnSync("ffmpeg", ["-version"]).status === 0
const hasVideoToolbox = process.platform === "darwin" && spawnSync("swift", ["--version"]).status === 0
const decodePoster = () => execFileSync("ffmpeg", [
  "-loglevel", "error", "-i", assetPath("idle.webp"), "-pix_fmt", "bgra", "-f", "rawvideo", "-",
], { maxBuffer: 1100 * 880 * 4 })

await test("idle VP9 loops at the exact poster pixels including alpha", {
  skip: !hasDecoder && "requires FFmpeg with libvpx",
}, () => {
  const hashes = execFileSync("ffmpeg", [
    // Use scalar color conversion so CPU-specific SIMD rounding cannot change the pixel hash.
    "-loglevel", "error", "-cpuflags", "0", "-c:v", "libvpx-vp9", "-i", assetPath("idle.webm"),
    "-pix_fmt", "bgra", "-f", "framehash", "-",
  ], { encoding: "utf8" })
  assert.match(hashes, /#tb 0: 1\/30/u)
  const frames = hashes.trim().split("\n").filter((line) => !line.startsWith("#")).map((line) => line.split(", ").at(-1))
  assert.equal(frames.length, 60)
  const poster = createHash("sha256").update(decodePoster()).digest("hex")
  assert.equal(frames[0], poster)
  assert.equal(frames.at(-1), poster)
  assert.notEqual(frames[30], poster)
})

await test("VideoToolbox decodes both idle HEVC endpoints exactly including alpha", {
  skip: (!hasVideoToolbox || !hasDecoder) && "requires macOS, Swift and FFmpeg",
}, () => {
  execFileSync("swift", [fileURLToPath(new URL("checkIdle.swift", import.meta.url)), assetPath("idle.mov")], {
    input: decodePoster(),
  })
})
