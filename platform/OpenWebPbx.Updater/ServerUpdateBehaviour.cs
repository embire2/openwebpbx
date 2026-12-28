namespace OpenWebPbx.Updater;

public static class ServerUpdateBehaviour
{
    public static TimeSpan CheckInterval(string platform) => platform == "windows-x64" ? TimeSpan.FromMinutes(5) : TimeSpan.FromHours(6);
    // Legacy Windows policies may say automatic even though installation required approval.
    public static UpdatePolicy EffectivePolicy(string platform, UpdatePolicy policy) =>
        platform == "windows-x64" && !(policy.Mode == "automatic" && policy.WindowsAutoConsent)
            ? policy with { Mode = "download" } : policy;
    public static string Notice(string version) => $"Your Windows Server PBX system has a new update {version} - you must update in order to continue using the service.";
}
