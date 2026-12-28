using System.IO.Compression;
using Npgsql;

namespace OpenWebPbx.Updater;

public interface IWindowsUpdateStorage
{
    Task Check(ReleaseAsset asset, string? archive, CancellationToken ct);
}

// The signed upgrade can keep the parent extraction while the delegated helper
// extracts a second copy. The backup and the replacement files must coexist.
public sealed class WindowsUpdateStorage(UpdaterPaths paths, NpgsqlDataSource database) : IWindowsUpdateStorage
{
    private const long GiB = 1L << 30;
    private const long Minimum = 10 * GiB;

    public static long InstallationBytes(long expanded, long backup)
    {
        if (expanded < 0 || backup < 0) throw new ArgumentOutOfRangeException();
        return Math.Max(Minimum, checked(3 * expanded + backup + 2 * GiB));
    }

    private static void Require(DriveInfo drive, long required)
    {
        var free = drive.AvailableFreeSpace;
        if (free < required)
            throw new InvalidDataException(FormattableString.Invariant(
                $"Low disk space on {drive.Name} ({free / (double)GiB:F1} GiB free). Allow at least {(required + GiB - 1) / GiB} GiB free for staging and recovery. Expand storage and check for updates again."));
    }

    private static long FolderBytes(string path, CancellationToken ct)
    {
        var directory = new DirectoryInfo(path);
        if (!directory.Exists) return 0;
        var options = new EnumerationOptions {
            RecurseSubdirectories = true, IgnoreInaccessible = false, AttributesToSkip = FileAttributes.ReparsePoint
        };
        long size = 0;
        foreach (var file in directory.EnumerateFiles("*", options))
        {
            ct.ThrowIfCancellationRequested();
            try { size = checked(size + file.Length); }
            catch (FileNotFoundException) { /* A temporary file disappeared. */ }
        }
        return size;
    }

    public async Task Check(ReleaseAsset asset, string? archive, CancellationToken ct)
    {
        var drive = new DriveInfo(Path.GetPathRoot(Path.GetFullPath(paths.Data))!);
        if (archive is null)
        {
            var cached = File.Exists(Path.Combine(paths.Downloads, asset.Sha256 + ".archive"));
            Require(drive, checked(Minimum + (cached ? 0 : asset.Bytes)));
            return;
        }

        Require(drive, Minimum);
        try
        {
            long expanded;
            using (var zip = ZipFile.OpenRead(archive))
                expanded = zip.Entries.Sum(entry => entry.Length);
            // Match the upgrade helper's copied trees. Never walk the retained
            // backups, updater cache or live PostgreSQL files.
            var common = Environment.GetFolderPath(Environment.SpecialFolder.CommonApplicationData);
            var state = Path.Combine(common, "OpenWebPBX");
            var folders = new[] {
                @"C:\OpenWebPBX\web", @"C:\OpenWebPBX\server", @"C:\OpenWebPBX\desktop",
                @"C:\OpenWebPBX\php", @"C:\OpenWebPBX\tools", @"C:\Program Files\FreeSWITCH",
                Path.Combine(common, "fusionpbx"), Path.Combine(state, "storage"), Path.Combine(state, "phone-tls")
            };
            await using var query = database.CreateCommand("select pg_database_size(current_database())");
            var databaseBytes = (long)(await query.ExecuteScalarAsync(ct) ?? throw new InvalidOperationException());
            var backup = checked(databaseBytes + folders.Sum(path => FolderBytes(path, ct)));
            Require(drive, InstallationBytes(expanded, backup));
        }
        catch (Exception e) when (e is UnauthorizedAccessException or IOException or OverflowException or NpgsqlException)
        {
            throw new InvalidDataException("Unable to check storage for the recovery backup. Review database and disk availability before retrying.");
        }
    }
}
