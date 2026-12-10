// SPDX-License-Identifier: AGPL-3.0-or-later
import SwiftUI
#if os(iOS)
import UIKit
#else
import AppKit
#endif

/// Native Linphone render targets for peer video and the local camera preview.
struct AppleCallVideoSurface: View {
    let engine: ApplePhoneEngine

    var body: some View {
        VideoRenderTargets(engine: engine)
            .background(.black)
            .clipShape(RoundedRectangle(cornerRadius: 14))
            .accessibilityLabel("Call video")
    }
}

#if os(iOS)
private struct VideoRenderTargets: UIViewRepresentable {
    let engine: ApplePhoneEngine

    func makeCoordinator() -> Coordinator { Coordinator(engine: engine) }

    func makeUIView(context: Context) -> UIView {
        let container = UIView()
        let remote = UIView()
        let preview = UIView()
        for view in [remote, preview] {
            view.translatesAutoresizingMaskIntoConstraints = false
            view.clipsToBounds = true
            container.addSubview(view)
        }
        preview.layer.cornerRadius = 8
        NSLayoutConstraint.activate([
            remote.leadingAnchor.constraint(equalTo: container.leadingAnchor),
            remote.trailingAnchor.constraint(equalTo: container.trailingAnchor),
            remote.topAnchor.constraint(equalTo: container.topAnchor),
            remote.bottomAnchor.constraint(equalTo: container.bottomAnchor),
            preview.widthAnchor.constraint(equalTo: container.widthAnchor, multiplier: 0.26),
            preview.heightAnchor.constraint(equalTo: preview.widthAnchor, multiplier: 1.3),
            preview.trailingAnchor.constraint(equalTo: container.trailingAnchor, constant: -10),
            preview.bottomAnchor.constraint(equalTo: container.bottomAnchor, constant: -10)
        ])
        context.coordinator.remote = remote
        engine.attachVideo(remote: remote, preview: preview)
        return container
    }

    func updateUIView(_ uiView: UIView, context: Context) {}

    static func dismantleUIView(_ uiView: UIView, coordinator: Coordinator) {
        if let remote = coordinator.remote { coordinator.engine?.detachVideo(remote: remote) }
    }

    @MainActor
    final class Coordinator {
        weak var engine: ApplePhoneEngine?
        weak var remote: UIView?

        init(engine: ApplePhoneEngine) {
            self.engine = engine
        }
    }
}
#else
private struct VideoRenderTargets: NSViewRepresentable {
    let engine: ApplePhoneEngine

    func makeCoordinator() -> Coordinator { Coordinator(engine: engine) }

    func makeNSView(context: Context) -> NSView {
        let container = NSView()
        let remote = NSView()
        let preview = NSView()
        for view in [remote, preview] {
            view.translatesAutoresizingMaskIntoConstraints = false
            view.wantsLayer = true
            view.layer?.masksToBounds = true
            container.addSubview(view)
        }
        preview.layer?.cornerRadius = 8
        NSLayoutConstraint.activate([
            remote.leadingAnchor.constraint(equalTo: container.leadingAnchor),
            remote.trailingAnchor.constraint(equalTo: container.trailingAnchor),
            remote.topAnchor.constraint(equalTo: container.topAnchor),
            remote.bottomAnchor.constraint(equalTo: container.bottomAnchor),
            preview.widthAnchor.constraint(equalTo: container.widthAnchor, multiplier: 0.23),
            preview.heightAnchor.constraint(equalTo: preview.widthAnchor, multiplier: 0.75),
            preview.trailingAnchor.constraint(equalTo: container.trailingAnchor, constant: -12),
            preview.bottomAnchor.constraint(equalTo: container.bottomAnchor, constant: -12)
        ])
        context.coordinator.remote = remote
        engine.attachVideo(remote: remote, preview: preview)
        return container
    }

    func updateNSView(_ nsView: NSView, context: Context) {}

    static func dismantleNSView(_ nsView: NSView, coordinator: Coordinator) {
        if let remote = coordinator.remote { coordinator.engine?.detachVideo(remote: remote) }
    }

    @MainActor
    final class Coordinator {
        weak var engine: ApplePhoneEngine?
        weak var remote: NSView?

        init(engine: ApplePhoneEngine) {
            self.engine = engine
        }
    }
}
#endif
