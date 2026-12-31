// FFmpeg only exposes the base layer of HEVC with alpha. Decode as Safari does.
import AVFoundation

let poster = FileHandle.standardInput.readDataToEndOfFile()
let asset = AVURLAsset(url: URL(fileURLWithPath: CommandLine.arguments[1]))
let track = try await asset.loadTracks(withMediaType: .video)[0]
let characteristics = try await track.load(.mediaCharacteristics)
precondition(characteristics.contains(.containsAlphaChannel))
let rowBytes = 1100 * 4
precondition(poster.count == rowBytes * 880)
let reader = try AVAssetReader(asset: asset)
let output = AVAssetReaderTrackOutput(track: track, outputSettings: [
    kCVPixelBufferPixelFormatTypeKey as String: kCVPixelFormatType_32BGRA
])
reader.add(output)
reader.startReading()
var count = 0
while let sample = output.copyNextSampleBuffer(), let pixels = CMSampleBufferGetImageBuffer(sample) {
    defer { count += 1 }
    guard count == 0 || count == 59 else { continue }
    CVPixelBufferLockBaseAddress(pixels, .readOnly)
    defer { CVPixelBufferUnlockBaseAddress(pixels, .readOnly) }
    precondition(CVPixelBufferGetWidth(pixels) == 1100 && CVPixelBufferGetHeight(pixels) == 880)
    let base = CVPixelBufferGetBaseAddress(pixels)!
    let stride = CVPixelBufferGetBytesPerRow(pixels)
    poster.withUnsafeBytes { bytes in
        for y in 0..<880 {
            precondition(memcmp(base + y * stride, bytes.baseAddress! + y * rowBytes, rowBytes) == 0,
                         "Frame \(count) differs from poster at row \(y)")
        }
    }
}
precondition(reader.status == .completed && count == 60)
