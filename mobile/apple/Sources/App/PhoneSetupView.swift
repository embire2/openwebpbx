// SPDX-License-Identifier: AGPL-3.0-or-later
import SwiftUI
import AVFoundation
import UniformTypeIdentifiers
import Vision

@MainActor
struct PhoneSetupView: View {
    @EnvironmentObject private var model: FreePhoneModel
    @Environment(\.dismiss) private var dismiss
    @State private var extensionNumber = ""
    @State private var password = ""
    @State private var importing = false
    @State private var scanning = false
    @State private var busy = false
    @State private var error: String?
    @State private var work: Task<Void, Never>?

    var body: some View {
        ScrollView {
            VStack(alignment: .leading, spacing: 16) {
                HStack {
                    Text("Connect your extension").font(.title2.bold())
                    Spacer()
                    Button("Close", role: .cancel) { dismiss() }
                        .disabled(busy)
                }
                Label(PhoneSetup.hostname, systemImage: "lock.shield").font(.callout)
                if let setup = model.setup {
                    Text("Ready to connect using your OpenWeb setup code.")
                        .foregroundStyle(.secondary)
                    Button("Connect extension") { run { try await model.enroll(setup) } }
                        .buttonStyle(.borderedProminent)
                    Button("Use a different method") { model.setup = nil }.disabled(busy)
                } else {
                    ViewThatFits {
                        HStack { setupButtons }
                        VStack(alignment: .leading) { setupButtons }
                    }
                    Divider()
                    Text("Sign in manually").font(.headline)
                    TextField("Extension", text: $extensionNumber)
                        #if os(iOS)
                        .keyboardType(.numberPad)
                        #endif
                        .textContentType(.username)
                        .textFieldStyle(.roundedBorder)
                    SecureField("App password", text: $password)
                        .textContentType(.password)
                        .textFieldStyle(.roundedBorder)
                    Button("Sign in") { run { try await model.login(extensionNumber: extensionNumber, password: password) } }
                        .buttonStyle(.borderedProminent)
                        .disabled(extensionNumber.isEmpty || password.isEmpty)
                }
                if busy { ProgressView("Connecting") }
                if let error { Text(error).foregroundStyle(.red).font(.callout) }
            }
            .padding(24)
        }
        .frame(minWidth: 290, idealWidth: 430, minHeight: 360, idealHeight: 460)
        .interactiveDismissDisabled(busy)
        .fileImporter(isPresented: $importing, allowedContentTypes: [
            UTType(exportedAs: "com.openweb.pbx.provisioning"), .image
        ]) { result in
            switch result {
            case .success(let url): read(url)
            case .failure: error = "The selected file could not be opened."
            }
        }
        .sheet(isPresented: $scanning) {
            CameraQRView { value in
                do { try model.receiveSetup(value); error = nil }
                catch { self.error = error.localizedDescription }
                scanning = false
            }
        }
        .onDisappear {
            work?.cancel()
            password = ""
        }
    }

    @ViewBuilder
    private var setupButtons: some View {
        Button("Scan QR code", systemImage: "qrcode.viewfinder") { scanning = true }
        Button("Open setup file or QR image", systemImage: "folder") { importing = true }
    }

    private func read(_ url: URL) {
        if url.pathExtension.lowercased() == "openwebpbx" {
            do { try model.importSetup(url); error = nil }
            catch { self.error = error.localizedDescription }
            return
        }
        work?.cancel()
        busy = true
        work = Task {
            defer { busy = false }
            do {
                let raw = try await Task.detached(priority: .userInitiated) { try decodeQRImage(url) }.value
                try Task.checkCancellation()
                try model.receiveSetup(raw)
                error = nil
            } catch is CancellationError {
                return
            } catch {
                self.error = error.localizedDescription
            }
        }
    }

    private func run(_ operation: @escaping () async throws -> Void) {
        guard !busy else { return }
        error = nil
        busy = true
        work = Task {
            defer { busy = false; password = "" }
            do {
                try await operation()
                dismiss()
            } catch is CancellationError {
                return
            } catch {
                self.error = error.localizedDescription
            }
        }
    }
}

private func decodeQRImage(_ url: URL) throws -> String {
    let scoped = url.startAccessingSecurityScopedResource()
    defer { if scoped { url.stopAccessingSecurityScopedResource() } }
    let values = try url.resourceValues(forKeys: [.isRegularFileKey, .fileSizeKey])
    guard values.isRegularFile == true, let size = values.fileSize, size <= 8 * 1024 * 1024 else {
        throw PhoneUIError("Choose a QR image under 8 MB.")
    }
    let file = try FileHandle(forReadingFrom: url)
    defer { try? file.close() }
    let image = try file.read(upToCount: 8 * 1024 * 1024 + 1) ?? Data()
    guard image.count <= 8 * 1024 * 1024 else { throw PhoneUIError("Choose a QR image under 8 MB.") }
    let request = VNDetectBarcodesRequest()
    request.symbologies = [.qr]
    try VNImageRequestHandler(data: image).perform([request])
    let codes = Set((request.results ?? []).compactMap(\.payloadStringValue))
    guard codes.count == 1, let code = codes.first else {
        throw PhoneUIError("Choose an image containing one setup QR code.")
    }
    return code
}

@MainActor
private struct CameraQRView: View {
    @Environment(\.dismiss) private var dismiss
    @StateObject private var camera = SetupQRScanner()
    let scanned: (String) -> Void

    var body: some View {
        VStack(spacing: 16) {
            Text("Scan your OpenWeb QR code").font(.headline)
            QRPreview(session: camera.session)
                .frame(minWidth: 265, minHeight: 245)
                .background(.black)
                .clipShape(RoundedRectangle(cornerRadius: 17))
            if let issue = camera.issue {
                Text(issue).foregroundStyle(.secondary)
            }
            Button("Cancel") { dismiss() }
        }
        .padding(20)
        .task {
            camera.found = scanned
            await camera.start()
        }
        .onDisappear { camera.stop() }
    }
}

private final class SetupQRScanner: NSObject, ObservableObject, AVCaptureMetadataOutputObjectsDelegate, @unchecked Sendable {
    @Published var issue: String?
    let session = AVCaptureSession()
    private let capture = DispatchQueue(label: "com.openweb.pbx.qr")
    var found: ((String) -> Void)?
    private var configured = false

    @MainActor
    func start() async {
        let allowed = await AVCaptureDevice.requestAccess(for: .video)
        guard !Task.isCancelled else { return }
        guard allowed else { issue = "Allow camera access in Settings or open a QR image."; return }
        capture.async { [self] in
            if !configured {
                session.beginConfiguration()
                defer { session.commitConfiguration() }
                guard let device = AVCaptureDevice.default(for: .video),
                      let input = try? AVCaptureDeviceInput(device: device),
                      session.canAddInput(input) else {
                    DispatchQueue.main.async { self.issue = "A camera is unavailable. Open a QR image instead." }
                    return
                }
                let output = AVCaptureMetadataOutput()
                guard session.canAddOutput(output) else {
                    DispatchQueue.main.async { self.issue = "This camera cannot scan QR codes. Open a QR image instead." }
                    return
                }
                session.addInput(input)
                session.addOutput(output)
                output.setMetadataObjectsDelegate(self, queue: .main)
                output.metadataObjectTypes = [.qr]
                configured = true
            }
            if !session.isRunning { session.startRunning() }
        }
    }

    @MainActor
    func stop() {
        found = nil
        capture.async { [session] in
            if session.isRunning { session.stopRunning() }
        }
    }

    func metadataOutput(_ output: AVCaptureMetadataOutput,
                        didOutput metadataObjects: [AVMetadataObject], from connection: AVCaptureConnection) {
        guard let code = metadataObjects.compactMap({ ($0 as? AVMetadataMachineReadableCodeObject)?.stringValue }).first,
              let found else { return }
        self.found = nil
        found(code)
    }
}

#if os(iOS)
import UIKit

private struct QRPreview: UIViewRepresentable {
    let session: AVCaptureSession
    func makeUIView(context: Context) -> CameraPreviewView {
        let view = CameraPreviewView()
        view.preview.session = session
        view.preview.videoGravity = .resizeAspectFill
        return view
    }
    func updateUIView(_ uiView: CameraPreviewView, context: Context) {}

    final class CameraPreviewView: UIView {
        override class var layerClass: AnyClass { AVCaptureVideoPreviewLayer.self }
        var preview: AVCaptureVideoPreviewLayer { layer as! AVCaptureVideoPreviewLayer }
    }
}
#else
import AppKit

private struct QRPreview: NSViewRepresentable {
    let session: AVCaptureSession
    func makeNSView(context: Context) -> NSView {
        let view = NSView()
        let preview = AVCaptureVideoPreviewLayer(session: session)
        preview.videoGravity = .resizeAspectFill
        view.wantsLayer = true
        view.layer = preview
        return view
    }
    func updateNSView(_ nsView: NSView, context: Context) {}
}
#endif
