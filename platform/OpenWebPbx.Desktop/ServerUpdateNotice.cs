using System.Text.Json;
using System.Text.RegularExpressions;

namespace OpenWebPbx_Desktop;

public sealed record ServerUpdateNotice(string Version, bool Ready)
{
    public string Message => $"Your Windows Server PBX system has a new update {Version} - you must update in order to continue using the service.";
    public static ServerUpdateNotice? Read(JsonElement status)
    {
        if (status.ValueKind != JsonValueKind.Object ||
            !status.TryGetProperty("platform", out var platform) || platform.ValueKind != JsonValueKind.String || platform.GetString() != "windows-x64" ||
            !status.TryGetProperty("update_required", out var required) || required.ValueKind != JsonValueKind.True ||
            !status.TryGetProperty("available_version", out var available) || available.ValueKind != JsonValueKind.String ||
            !status.TryGetProperty("installed_version", out var installed) || installed.ValueKind != JsonValueKind.String) return null;
        var version = available.GetString()!; var previous = installed.GetString()!;
        const string pattern = @"\A(0|[1-9][0-9]{0,4})\.(0|[1-9][0-9]{0,4})\.(0|[1-9][0-9]{0,4})\z";
        if (!Regex.IsMatch(version, pattern, RegexOptions.CultureInvariant) || !Regex.IsMatch(previous, pattern, RegexOptions.CultureInvariant) ||
            !System.Version.TryParse(version, out var next) || !System.Version.TryParse(previous, out var current) || next <= current) return null;
        var ready = status.TryGetProperty("download_ready", out var flag) && flag.ValueKind == JsonValueKind.True;
        // A verified cached download remains present while checking, waiting or installing.
        if (status.TryGetProperty("state", out var state))
            ready &= state.ValueKind == JsonValueKind.String && state.GetString() is ("ready" or "waiting_window");
        return new(version, ready);
    }
}

/// The worker owns install status. The desktop owns only the outcome of the UAC request.
public sealed record UpdateRequestFeedback(string Version, string Message, DateTimeOffset? QueuedAt = null)
{
    public static UpdateRequestFeedback FromExit(string version, int code, DateTimeOffset now) => code switch
    {
        0 => new(version, "Update requested. Waiting for the updater to check the release and active calls.", now),
        10 => new(version, "The local updater settings need attention. Review the installed service and open update details."),
        11 => new(version, "The OpenWebPBXUpdater service is stopped. Check its status before retrying."),
        12 => new(version, "Another request is pending. Open update details and wait for that request to finish."),
        13 => new(version, "The update queue could not be reached. Check the local database and open update details before retrying."),
        14 => new(version, "Backup recovery is holding updates. Finish recovery before requesting installation."),
        _ => new(version, "The update request could not be confirmed. Open update details to check the signed-in Admin page.")
    };

    public UpdateRequestFeedback? Refresh(string? version, string? state, DateTimeOffset now)
    {
        if (version != Version || state is "installing" or "waiting_calls" or "error" or "rolled_back" or
            "recovery_required" or "completed" or "up_to_date" or "maintenance") return null;
        if (QueuedAt is { } queued && now - queued >= TimeSpan.FromMinutes(1))
            return new(Version, "The request was queued. Open update details to check its progress and the updater service.");
        return this;
    }
}
