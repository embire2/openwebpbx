using System.Net;
using System.Net.Http.Json;
using System.Text;
using System.Text.Json;
using System.Text.RegularExpressions;

namespace OpenWebPbx.Server;

/// <summary>Synthesizes administrator-authored prompts before any call uses them.</summary>
internal sealed class PromptNarrator(IHttpClientFactory clients, IConfiguration settings, string timeoutSetting)
{
    internal const string DefaultVoice = "keoma";
    internal const string KeomaId = "i8SlcaZfyeP1st7wHsjM";
    internal const string SpeechModel = "eleven_v4";
    internal const int SampleRate = 16000;
    private const int ChunkLength = 4000;
    private const long MaxWaveData = uint.MaxValue - 37L;
    private static readonly IReadOnlyDictionary<string, VoiceProfile> Voices = LoadVoices();

    internal sealed record VoiceProfile(string Name, string Group, string Id);

    private static Dictionary<string, VoiceProfile> LoadVoices()
    {
        using var resource = typeof(PromptNarrator).Assembly.GetManifestResourceStream("OpenWebPbx.PromptVoices.json")
            ?? throw new InvalidDataException("The narrator catalog is missing.");
        return JsonSerializer.Deserialize<Dictionary<string, VoiceProfile>>(resource, JsonSerializerOptions.Web)
            ?? throw new InvalidDataException("The narrator catalog could not be read.");
    }

    internal VoiceProfile Voice(string key)
    {
        if (!Voices.TryGetValue(key, out var voice))
            throw new InvalidDataException("Choose a narrator from the voice catalog.");
        var id = settings[$"ElevenLabs:Voices:{key}"] ?? voice.Id;
        if (!Regex.IsMatch(id, @"\A[a-zA-Z0-9]{20}\z"))
            throw new InvalidDataException("The configured narrator voice ID is invalid.");
        return voice with { Id = id };
    }

    internal async Task CheckKeoma(VoiceProfile voice, CancellationToken ct)
    {
        using var timeout = ProviderDeadline(ct);
        using var request = ProviderRequest(HttpMethod.Get, $"voices/{voice.Id}");
        using var client = clients.CreateClient("voice");
        using var response = await client.SendAsync(request, timeout.Token);
        // Voice metadata and speech are separate permissions. Only the built-in,
        // pinned Keoma ID can be used without a name check. The speech request
        // still has to succeed for this exact voice before audio is published.
        if (voice.Id == KeomaId &&
            response.StatusCode is HttpStatusCode.Unauthorized or HttpStatusCode.Forbidden)
        {
            var error = await response.Content.ReadFromJsonAsync<JsonElement>(timeout.Token);
            if (error.ValueKind == JsonValueKind.Object &&
                error.TryGetProperty("detail", out var detail) && detail.ValueKind == JsonValueKind.Object &&
                detail.TryGetProperty("status", out var status) && status.ValueKind == JsonValueKind.String &&
                status.GetString() == "missing_permissions")
                return;
        }
        if (!response.IsSuccessStatusCode)
            throw new IOException("Keoma is unavailable on the configured ElevenLabs account.");
        var metadata = await response.Content.ReadFromJsonAsync<JsonElement>(timeout.Token);
        if (!metadata.TryGetProperty("name", out var name) || name.GetString() != "Keoma")
            throw new IOException("The configured Keoma voice needs review.");
    }

    internal async Task WriteWave(string text, VoiceProfile voice, Stream destination, long maxDataBytes,
        Func<CancellationToken, Task> beforeChunk, CancellationToken ct)
    {
        var limit = Math.Min(maxDataBytes, MaxWaveData);
        var start = destination.Position;
        WriteHeader(destination, 0);
        var buffer = new byte[16384];
        long total = 0;
        foreach (var chunk in SplitText(text))
        {
            ct.ThrowIfCancellationRequested();
            await beforeChunk(ct);
            using var timeout = ProviderDeadline(ct);
            var token = timeout.Token;
            using var request = ProviderRequest(HttpMethod.Post, $"text-to-speech/{voice.Id}?output_format=pcm_16000");
            request.Content = JsonContent.Create(new { text = chunk, model_id = SpeechModel });
            using var client = clients.CreateClient("voice");
            using var response = await client.SendAsync(request, HttpCompletionOption.ResponseHeadersRead, token);
            if (!response.IsSuccessStatusCode)
                throw new IOException("ElevenLabs could not generate this prompt with the selected voice.");
            var mediaType = response.Content.Headers.ContentType?.MediaType;
            if (mediaType is not (null or "audio/pcm" or "application/octet-stream"))
                throw new IOException("ElevenLabs did not return 16 kHz PCM audio.");
            if (response.Content.Headers.ContentLength is long expected &&
                (expected < 160 || expected % 2 != 0 || expected > limit - total))
                throw new IOException("The voice response is incomplete or exceeds the available WAV size.");
            await using var source = await response.Content.ReadAsStreamAsync(token);
            long partLength = 0;
            int count;
            while ((count = await source.ReadAsync(buffer, token)) != 0)
            {
                if (partLength + count > limit - total)
                    throw new IOException("The voice response exceeds the available WAV size.");
                await destination.WriteAsync(buffer.AsMemory(0, count), token);
                partLength += count;
            }
            if (partLength < 160 || partLength % 2 != 0 ||
                (response.Content.Headers.ContentLength is long length && length != partLength))
                throw new IOException("The voice response is incomplete.");
            total += partLength;
        }
        if (total == 0)
            throw new InvalidDataException("Type the prompt you want the narrator to read.");
        ct.ThrowIfCancellationRequested();
        destination.Position = start;
        WriteHeader(destination, checked((uint)total));
        destination.Position = start + 44 + total;
        await destination.FlushAsync(ct);
    }

    internal async Task SaveWave(string text, VoiceProfile voice, string path, long maxDataBytes,
        Func<CancellationToken, Task> beforeChunk, CancellationToken ct)
    {
        var temporary = path + "." + Guid.NewGuid().ToString("N") + ".tmp";
        try
        {
            var options = new FileStreamOptions
            {
                Mode = FileMode.CreateNew,
                Access = FileAccess.Write,
                Share = FileShare.None,
                Options = FileOptions.Asynchronous
            };
            if (!OperatingSystem.IsWindows())
                options.UnixCreateMode = UnixFileMode.UserRead | UnixFileMode.UserWrite | UnixFileMode.GroupRead;
            await using (var output = new FileStream(temporary, options))
                await WriteWave(text, voice, output, maxDataBytes, beforeChunk, ct);
            if (!OperatingSystem.IsWindows())
                File.SetUnixFileMode(temporary, UnixFileMode.UserRead | UnixFileMode.UserWrite | UnixFileMode.GroupRead);
            ct.ThrowIfCancellationRequested();
            File.Move(temporary, path, true);
        }
        finally { File.Delete(temporary); }
    }

    private HttpRequestMessage ProviderRequest(HttpMethod method, string path)
    {
        var request = new HttpRequestMessage(method, $"https://api.elevenlabs.io/v1/{path}");
        request.Headers.Add("xi-api-key", settings["ElevenLabs:ApiKey"]);
        return request;
    }

    private CancellationTokenSource ProviderDeadline(CancellationToken ct)
    {
        var configured = settings[timeoutSetting];
        var seconds = 90;
        if (configured is not null && (!int.TryParse(configured, out seconds) || seconds is < 1 or > 90))
            throw new InvalidDataException("The narration provider deadline must be between one and ninety seconds.");
        var source = CancellationTokenSource.CreateLinkedTokenSource(ct);
        source.CancelAfter(TimeSpan.FromSeconds(seconds));
        return source;
    }

    private static IEnumerable<string> SplitText(string text)
    {
        for (var offset = 0; offset < text.Length;)
        {
            var end = offset + Math.Min(ChunkLength, text.Length - offset);
            if (end < text.Length)
            {
                if (char.IsHighSurrogate(text[end - 1])) end--;
                // Split near the limit, preferring a paragraph or sentence boundary.
                var whitespace = 0;
                var sentence = 0;
                for (var index = end - 1; index >= offset + ChunkLength / 2; index--)
                {
                    if (!char.IsWhiteSpace(text[index])) continue;
                    if (whitespace == 0) whitespace = index + 1;
                    if (index > offset && (text[index - 1] is '.' or '!' or '?' or '。' or '！' or '？' ||
                        (text[index] == '\n' && text[index - 1] == '\n')))
                    {
                        sentence = index + 1;
                        break;
                    }
                }
                if (sentence != 0) end = sentence;
                else if (whitespace != 0) end = whitespace;
            }
            var chunk = text[offset..end];
            if (!string.IsNullOrWhiteSpace(chunk)) yield return chunk;
            offset = end;
        }
    }

    internal static void WriteHeader(Stream destination, uint dataLength)
    {
        using var writer = new BinaryWriter(destination, Encoding.ASCII, true);
        writer.Write("RIFF"u8); writer.Write(36U + dataLength); writer.Write("WAVEfmt "u8); writer.Write(16);
        writer.Write((short)1); writer.Write((short)1); writer.Write(SampleRate); writer.Write(SampleRate * 2);
        writer.Write((short)2); writer.Write((short)16); writer.Write("data"u8); writer.Write(dataLength);
    }
}
