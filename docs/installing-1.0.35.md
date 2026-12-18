# Install OpenWeb PBX 1.0.35 on Debian 13

This standalone candidate targets clean Debian 13 amd64. Verify the archive’s SHA-256, extract into an empty folder, run `sudo ./install.sh` there and follow the setup address. It includes PostgreSQL setup, FreeSWITCH, the web application and the independent updater. A clean installation needs no previous PBX.

Complete managed-address setup, then check **System → Software Updates** for the installed version. On existing servers, wait for a qualified signed update in Software Updates. Keep a recovery copy and verify registrations and calling before retiring the previous server.

Open **Admin → Users**, choose a saved extension and select **Call Log**. The log uses the PBX time zone and lists 100 completed calls per page. Choose **Older** or **Newer** to browse and **Latest calls** to refresh. Incoming rows show the caller number received by the PBX. Outgoing rows show the originating extension and the dialled number. Restored rows can show only the identity retained by the source system.

**Answered** means the switch connected a call leg or the imported history recorded an answer. It cannot establish who spoke or distinguish a remote carrier's answering service from a person. PBX voicemail is separate and contributes zero talk time. New records use bridge time and subtract recorded hold time. Older connected records can only use the timing the system kept. **Unknown** indicates insufficient evidence. Staff need existing personal or department reporting access to the extension as well as access to its editor.
