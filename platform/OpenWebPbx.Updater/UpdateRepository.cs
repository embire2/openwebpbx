using Npgsql;
using NpgsqlTypes;
using System.Text.Json;

namespace OpenWebPbx.Updater;

public sealed class UpdateRepository(NpgsqlDataSource data)
{
    public async Task<bool> ActiveInstallation(Guid id, DateTimeOffset createdAt, CancellationToken ct)
    {
        await using var query = data.CreateCommand("select 1 from v_pbx_update_commands where command_uuid=@id and action='install' and status in ('pending','running') and created_at=@created and created_at>now()-interval '24 hours'");
        query.Parameters.AddWithValue("id", id); query.Parameters.AddWithValue("created", createdAt);
        return await query.ExecuteScalarAsync(ct) is not null;
    }
    // The caller checks Windows administrator membership and supplies the
    // fixed CommonApplicationData directory, never a command-line path.
    public static async Task<int> RequestFromRuntime(string stateRoot, CancellationToken ct)
    {
        try
        {
            if (RestoreGates.BlocksUpdate(stateRoot)) return 14;
            using var stream = File.OpenRead(Path.Combine(stateRoot, "runtime.json"));
            var settings = new ConfigurationBuilder().AddJsonStream(stream).Build();
            var connection = settings.GetConnectionString("Pbx");
            if (string.IsNullOrWhiteSpace(connection)) return 10;
            await using var source = NpgsqlDataSource.Create(connection);
            await new UpdateRepository(source).RequestInstallation(ct);
            return 0;
        }
        catch (ConflictingRequestException) { return 12; }
        catch (Exception e) when (e is NpgsqlException or OperationCanceledException or TimeoutException) { return 13; }
        catch (Exception e) when (e is IOException or UnauthorizedAccessException or InvalidDataException or
            JsonException or FormatException or ArgumentException or InvalidOperationException) { return 10; }
    }

    private sealed class ConflictingRequestException() : InvalidOperationException("Another update request is running.");

    // Called only by the elevated Windows CLI. Uses the same queue/lock as authenticated web requests.
    public async Task RequestInstallation(CancellationToken ct)
    {
        await using var connection = await data.OpenConnectionAsync(ct);
        await using var transaction = await connection.BeginTransactionAsync(ct);
        await using (var guard = new NpgsqlCommand("select pg_advisory_xact_lock(741103104)", connection, transaction)) await guard.ExecuteNonQueryAsync(ct);
        await using (var pending = new NpgsqlCommand("select case when action='install' and created_at>now()-interval '24 hours' then 'install' else 'busy' end from v_pbx_update_commands where status in ('pending','running') order by created_at limit 1", connection, transaction)) {
            var action = await pending.ExecuteScalarAsync(ct) as string;
            if (action is not null) {
                if (action != "install") throw new ConflictingRequestException();
                await transaction.CommitAsync(ct); return;
            }
        }
        await using (var insert = new NpgsqlCommand("insert into v_pbx_update_commands(command_uuid,action,message) values(@id,'install','Requested by a Windows administrator')", connection, transaction)) {
            insert.Parameters.AddWithValue("id", Guid.NewGuid()); await insert.ExecuteNonQueryAsync(ct);
        }
        await transaction.CommitAsync(ct);
    }
    public async Task<UpdatePolicy> Policy(CancellationToken ct)
    {
        await using var command = data.CreateCommand("select mode,maintenance_hour,maintenance_duration,coalesce(to_jsonb(p)->'windows_auto_consent'='true'::jsonb,false) from v_pbx_update_policies p where scope_key='instance'");
        await using var reader = await command.ExecuteReaderAsync(ct);
        if (!await reader.ReadAsync(ct)) return new("notify", 2, 2);
        return new(reader.GetString(0), reader.GetInt32(1), reader.GetInt32(2), reader.GetBoolean(3));
    }
    public async Task<UpdateCommand?> Claim(CancellationToken ct)
    {
        await using (var expired = data.CreateCommand("update v_pbx_update_commands set status='failed',finished_at=now(),message='This installation request expired. Request the update again when ready' where status='pending' and action='install' and created_at<now()-interval '24 hours'")) await expired.ExecuteNonQueryAsync(ct);
        await using var command = data.CreateCommand("with next as (select command_uuid from v_pbx_update_commands where status='pending' order by created_at for update skip locked limit 1) update v_pbx_update_commands set status='running',started_at=now(),message='Checking for updates' where command_uuid=(select command_uuid from next) returning command_uuid,action,created_at");
        await using var reader = await command.ExecuteReaderAsync(ct);
        return await reader.ReadAsync(ct) ? new(reader.GetGuid(0), reader.GetString(1), reader.GetFieldValue<DateTimeOffset>(2)) : null;
    }
    public async Task<List<UpdateCommand>> Running(CancellationToken ct)
    {
        var rows = new List<UpdateCommand>();
        await using var command = data.CreateCommand("select command_uuid,action,created_at from v_pbx_update_commands where status='running' order by created_at");
        await using var reader = await command.ExecuteReaderAsync(ct);
        while (await reader.ReadAsync(ct)) rows.Add(new(reader.GetGuid(0), reader.GetString(1), reader.GetFieldValue<DateTimeOffset>(2)));
        return rows;
    }
    public async Task Finish(UpdateCommand command, bool success, string message, CancellationToken ct)
    {
        await using var sql = data.CreateCommand("update v_pbx_update_commands set status=$2,message=$3,finished_at=now() where command_uuid=$1 and status='running'");
        sql.Parameters.AddWithValue(command.Id); sql.Parameters.AddWithValue(success ? "completed" : "failed"); sql.Parameters.AddWithValue(message);
        await sql.ExecuteNonQueryAsync(ct);
    }
    public async Task Retry(UpdateCommand command, string message, CancellationToken ct)
    {
        await using var sql = data.CreateCommand("update v_pbx_update_commands set status='pending',started_at=null,message=$2 where command_uuid=$1 and status='running'");
        sql.Parameters.AddWithValue(command.Id); sql.Parameters.AddWithValue(message); await sql.ExecuteNonQueryAsync(ct);
    }
    public async Task Status(UpdateStatus status, CancellationToken ct)
    {
        await using var sql = data.CreateCommand("insert into v_pbx_update_status(singleton,status_json,updated_at) values(1,$1,now()) on conflict(singleton) do update set status_json=excluded.status_json,updated_at=now()");
        sql.Parameters.AddWithValue(NpgsqlDbType.Jsonb, JsonSerializer.Serialize(status, UpdateJson.Options)); await sql.ExecuteNonQueryAsync(ct);
    }
    public async Task Heartbeat(CancellationToken ct)
    {
        await using var command = data.CreateCommand("update v_pbx_update_status set updated_at=now() where singleton=1"); await command.ExecuteNonQueryAsync(ct);
    }
}
