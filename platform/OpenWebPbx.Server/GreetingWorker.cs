using Npgsql;

namespace OpenWebPbx.Server;

/// <summary>Tenant greeting preparation is separate from live calling and never exposes provider credentials to the web UI.</summary>
public sealed class GreetingWorker(NpgsqlDataSource data, IHttpClientFactory clients, IConfiguration settings,
    SwitchClient engine, ILogger<GreetingWorker> log, OnboardingGate? onboarding = null) : BackgroundService
{
    public const string Voice = PromptNarrator.KeomaId;
    private readonly PromptNarrator narrator = new(clients, settings, "Greetings:ProviderTimeoutSeconds");
    public static string Introduction(string company, string category) =>
        $"You are about to create {Category(category)} for {company} - leave your message after the tone then press hash.";
    public static string Category(string category) => category switch {
        "voicemail" => "a voicemail greeting", "receptionist" => "a Digital Receptionist greeting", "queue_intro" => "a queue welcome greeting",
        "queue_wait" => "a queue waiting announcement", "hold_music" => "music on hold", "announcement" => "an announcement",
        _ => throw new InvalidDataException("Unknown greeting category.")
    };
    private string Root => settings["Greetings:MediaRoot"] ?? (OperatingSystem.IsWindows()
        ? Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.CommonApplicationData), "OpenWebPBX", "storage", "greetings")
        : "/var/lib/freeswitch/storage/openwebpbx");
    protected override async Task ExecuteAsync(CancellationToken stoppingToken)
    {
        using var timer = new PeriodicTimer(TimeSpan.FromSeconds(5));
        do {
            try { await Tick(stoppingToken); }
            catch (OperationCanceledException) when (stoppingToken.IsCancellationRequested) { break; }
            catch (Exception ex) { log.LogWarning("Greeting preparation needs attention ({ErrorType}).", ex.GetType().Name); }
        } while (await timer.WaitForNextTickAsync(stoppingToken));
    }
    public async Task Tick(CancellationToken ct)
    {
        // Reuse the native shared-read lease and durable maintenance hold. It
        // must cover heartbeat, preparation and dispatch, before any DB access.
        using var maintenance=OperatingSystem.IsWindows()
            ? WindowsCallRecordLease.TryAcquire(settings["Greetings:StateRoot"] ?? Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.CommonApplicationData),"OpenWebPBX"))
            : null;
        if (OperatingSystem.IsWindows() && maintenance is null) return;
        await using var db = await data.OpenConnectionAsync(ct);
        await using (var installed = new NpgsqlCommand("select to_regclass('v_pbx_greetings') is not null and to_regclass('v_pbx_greeting_uses') is not null and to_regclass('v_pbx_greeting_status') is not null",db))
            if (await installed.ExecuteScalarAsync(ct) is not true) return;
        await using (var status = new NpgsqlCommand("insert into v_pbx_greeting_status(singleton,provider_configured,checked_at) values(1,$1,now()) on conflict(singleton) do update set provider_configured=excluded.provider_configured,checked_at=now()",db)) {
            status.Parameters.AddWithValue(!string.IsNullOrWhiteSpace(settings["ElevenLabs:ApiKey"]));await status.ExecuteNonQueryAsync(ct);
        }
        await using (var expired = new NpgsqlCommand("update v_pbx_greetings set state='failed',last_result='Preparation interrupted. Choose Retry.',lease_until=null,updated_at=now() where state='preparing' and lease_until<now()",db)) await expired.ExecuteNonQueryAsync(ct);
        if (!string.IsNullOrWhiteSpace(settings["ElevenLabs:ApiKey"])) await Prepare(db,ct);
        await Dispatch(db,ct);
    }
    private async Task Prepare(NpgsqlConnection db, CancellationToken ct)
    {
        var access = onboarding is null ? null : await onboarding.Read(db, ct);
        Guid id, domain; string source, company, category, script, voiceKey;
        await using (var claim = new NpgsqlCommand("""
            with chosen as(select g.greeting_uuid from v_pbx_greetings g join v_domains d using(domain_uuid)
             join v_users u on u.user_uuid=g.created_by where g.state='pending' and g.attempts<3 and d.domain_enabled='true' and u.user_enabled='true'
             and not exists(select 1 from v_pbx_services s join v_pbx_tenants t using(tenant_uuid) where s.domain_uuid=g.domain_uuid and not t.enabled)
             and (not $1 or g.domain_uuid=any($2))
             order by g.created_at for update of g skip locked limit 1)
            update v_pbx_greetings g set state='preparing',attempts=attempts+1,lease_until=now()+interval '10 minutes',updated_at=now()
             from chosen where g.greeting_uuid=chosen.greeting_uuid returning g.greeting_uuid,g.domain_uuid,g.source,g.company_name,g.category,g.script,g.voice_key
            """,db)) {
        claim.Parameters.AddWithValue(access?.Required ?? false);claim.Parameters.AddWithValue(access?.Identifiers ?? Array.Empty<Guid>());
        await using (var reader=await claim.ExecuteReaderAsync(ct)) {
            if (!await reader.ReadAsync(ct)) return;
            id=reader.GetGuid(0);domain=reader.GetGuid(1);source=reader.GetString(2);company=reader.GetString(3);category=reader.GetString(4);script=reader.GetString(5);voiceKey=reader.GetString(6);
        }
        }
        if(onboarding is not null && !(await onboarding.Read(db,ct)).Allows(domain))return;
        var directory=Path.Combine(Root,domain.ToString("D"),"greetings",id.ToString("D"));
        try {
            Directory.CreateDirectory(directory);
            for (var item=new DirectoryInfo(directory); item is not null && item.FullName.StartsWith(Path.GetFullPath(Root),StringComparison.OrdinalIgnoreCase); item=item.Parent)
                if ((item.Attributes & FileAttributes.ReparsePoint)!=0) throw new IOException("Greeting storage contains a link.");
            if (!OperatingSystem.IsWindows()) File.SetUnixFileMode(directory,UnixFileMode.UserRead|UnixFileMode.UserWrite|UnixFileMode.UserExecute|UnixFileMode.GroupRead|UnixFileMode.GroupExecute);
            var selected = source == "text" ? voiceKey : PromptNarrator.DefaultVoice;
            var voice = narrator.Voice(selected);
            if (selected == PromptNarrator.DefaultVoice) await narrator.CheckKeoma(voice, ct);
            Task Heartbeat(CancellationToken token) => RenewPreparation(db, id, domain, token);
            if (source=="text") {
                var path=Path.Combine(directory,"audio.wav");
                await narrator.SaveWave(script, voice, path, long.MaxValue, Heartbeat, ct);
                await using var transaction=await db.BeginTransactionAsync(ct);
                await using var guard=new NpgsqlCommand("select name from v_pbx_greetings where greeting_uuid=$1 and domain_uuid=$2 and state='preparing' for update",db,transaction);
                guard.Parameters.AddWithValue(id);guard.Parameters.AddWithValue(domain);
                var currentName=await guard.ExecuteScalarAsync(ct) as string;
                if (currentName is null) { File.Delete(path);return; }
                await using var media=new NpgsqlCommand("insert into v_pbx_media(media_uuid,domain_uuid,category,source_path,file_path,title,created_at) values($1,$2,'prompts',$3,$4,$5,now())",db,transaction);
                media.Parameters.AddWithValue(id);media.Parameters.AddWithValue(domain);media.Parameters.AddWithValue("greetings/"+id.ToString("D"));media.Parameters.AddWithValue(path.Replace('\\','/'));media.Parameters.AddWithValue(currentName);await media.ExecuteNonQueryAsync(ct);
                await using var recording=new NpgsqlCommand("insert into v_recordings(recording_uuid,domain_uuid,recording_filename,recording_name) values($1,$2,$3,$4)",db,transaction);
                recording.Parameters.AddWithValue(Guid.NewGuid());recording.Parameters.AddWithValue(domain);recording.Parameters.AddWithValue(path.Replace('\\','/'));recording.Parameters.AddWithValue(currentName);await recording.ExecuteNonQueryAsync(ct);
                await using var ready=new NpgsqlCommand("update v_pbx_greetings set state='ready',media_uuid=$1,lease_until=null,last_result=$3,updated_at=now() where greeting_uuid=$1 and domain_uuid=$2",db,transaction);
                ready.Parameters.AddWithValue(id);ready.Parameters.AddWithValue(domain);ready.Parameters.AddWithValue("Narration ready · " + voice.Name);await ready.ExecuteNonQueryAsync(ct);await transaction.CommitAsync(ct);
            } else {
                const int instructionLimit = PromptNarrator.SampleRate * 2 * 180;
                await narrator.SaveWave(Introduction(company,category),voice,Path.Combine(directory,"instruction.wav"),instructionLimit,Heartbeat,ct);
                await narrator.SaveWave("Here is your greeting.",voice,Path.Combine(directory,"replay.wav"),instructionLimit,Heartbeat,ct);
                await narrator.SaveWave("Your greeting has been saved. Goodbye.",voice,Path.Combine(directory,"saved.wav"),instructionLimit,Heartbeat,ct);
                await using var ready=new NpgsqlCommand("update v_pbx_greetings set state='ready_to_call',lease_until=null,last_result='Ready to call the recording phone',updated_at=now() where greeting_uuid=$1 and domain_uuid=$2 and state='preparing'",db);
                ready.Parameters.AddWithValue(id);ready.Parameters.AddWithValue(domain);await ready.ExecuteNonQueryAsync(ct);
            }
        } catch (OperationCanceledException) when (ct.IsCancellationRequested) { throw; }
        catch (Exception ex) {
            await using var failed=new NpgsqlCommand("update v_pbx_greetings set state='failed',last_result='The voice service could not prepare this greeting. Check the ElevenLabs connection and selected voice, then choose Retry.',lease_until=null,updated_at=now() where greeting_uuid=$1 and domain_uuid=$2 and state='preparing'",db);
            failed.Parameters.AddWithValue(id);failed.Parameters.AddWithValue(domain);await failed.ExecuteNonQueryAsync(ct);
            log.LogWarning("Greeting voice preparation failed ({ErrorType}).",ex.GetType().Name);
        }
    }
    private static async Task RenewPreparation(NpgsqlConnection db,Guid id,Guid domain,CancellationToken ct)
    {
        await using var renewal = new NpgsqlCommand("""
            with owned as(update v_pbx_greetings g set lease_until=now()+interval '10 minutes'
              from v_domains d, v_users u where g.greeting_uuid=$1 and g.domain_uuid=$2 and g.state='preparing'
              and d.domain_uuid=g.domain_uuid and u.user_uuid=g.created_by and d.domain_enabled='true' and u.user_enabled='true'
              and not exists(select 1 from v_pbx_services s join v_pbx_tenants t using(tenant_uuid) where s.domain_uuid=g.domain_uuid and not t.enabled)
              returning 1)
            update v_pbx_greeting_status set checked_at=now() where singleton=1 and exists(select 1 from owned)
            """,db);
        renewal.Parameters.AddWithValue(id);
        renewal.Parameters.AddWithValue(domain);
        if (await renewal.ExecuteNonQueryAsync(ct) != 1)
            throw new InvalidOperationException("The greeting request is no longer active.");
    }
    private async Task Dispatch(NpgsqlConnection db,CancellationToken ct)
    {
        var access = onboarding is null ? null : await onboarding.Read(db, ct);
        // A call is never automatically redialled. An administrator must retry a failed recording.
        await using(var stale=new NpgsqlCommand("select greeting_uuid,call_uuid from v_pbx_greetings where state='calling' and lease_until<now() limit 10",db)) {
            var rows=new List<(Guid,Guid?)>();await using(var reader=await stale.ExecuteReaderAsync(ct))while(await reader.ReadAsync(ct))rows.Add((reader.GetGuid(0),reader.IsDBNull(1)?null:reader.GetGuid(1)));
            foreach(var (id,call) in rows){
                var alive=call is not null&&(await engine.Execute("uuid_exists "+call.Value.ToString("D"),ct)).Trim()=="true";
                await using var update=new NpgsqlCommand(alive?"update v_pbx_greetings set lease_until=now()+interval '2 minutes' where greeting_uuid=$1 and state='calling'":"update v_pbx_greetings set state='failed',lease_until=null,last_result='Recording call ended before the greeting was saved. Choose Retry.',updated_at=now() where greeting_uuid=$1 and state='calling'",db);
                update.Parameters.AddWithValue(id);await update.ExecuteNonQueryAsync(ct);
            }
        }
        await using var claim=new NpgsqlCommand("""
          with chosen as(select g.greeting_uuid from v_pbx_greetings g join v_domains d using(domain_uuid)
           join v_users u on u.user_uuid=g.created_by where g.state='ready_to_call' and d.domain_enabled='true' and u.user_enabled='true'
           and not exists(select 1 from v_pbx_services s join v_pbx_tenants t using(tenant_uuid) where s.domain_uuid=g.domain_uuid and not t.enabled)
           and (not $1 or g.domain_uuid=any($2))
           order by g.created_at for update of g skip locked limit 1)
          update v_pbx_greetings g set state='calling',call_uuid=gen_random_uuid(),lease_until=now()+interval '10 minutes',updated_at=now()
           from chosen where g.greeting_uuid=chosen.greeting_uuid returning g.greeting_uuid,g.domain_uuid
          """,db);
        claim.Parameters.AddWithValue(access?.Required ?? false);claim.Parameters.AddWithValue(access?.Identifiers ?? Array.Empty<Guid>());
        Guid? claimed=null;Guid domain=default;
        await using(var reader=await claim.ExecuteReaderAsync(ct))if(await reader.ReadAsync(ct)){claimed=reader.GetGuid(0);domain=reader.GetGuid(1);}
        if(claimed is Guid greeting) {
            if(onboarding is not null && !(await onboarding.Read(db,ct)).Allows(domain))return;
            var answer=await engine.Execute("luarun app/pbx_greetings/call.lua "+greeting.ToString("D"),ct);
            if(!answer.StartsWith("+OK",StringComparison.Ordinal))throw new IOException("The recording call could not be dispatched.");
        }
    }
}
