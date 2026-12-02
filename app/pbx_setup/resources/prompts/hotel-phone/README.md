# Hotel phone announcements

These local English prompts were generated with FFmpeg's Flite filter and the `slt` voice. They are mono 8 kHz PCM WAV files and need no speech service at call time. The words below are the synthesis inputs. The clock time is read as four individual digits in 24-hour form.

| File stem | Text |
| --- | --- |
| wake-menu | Wake up calls. Press one to set a wake up call. Press two to hear your scheduled time. Press three to cancel it. Press zero to exit. |
| wake-time | Enter four digits in twenty four hour time. For seven thirty in the morning, enter zero seven three zero. |
| wake-proposed | Your wake up call will be on |
| wake-existing | Your wake up call is set for |
| wake-cancel | To cancel this wake up call, follow the next instruction. |
| housekeeping-room | Housekeeping. Enter the room phone extension, then press the pound key. |
| housekeeping-menu | Press one for clean. Press two for dirty. Press three for inspected. Press four for maintenance. Press zero to exit. |
| housekeeping-menu-minibar | Press one for clean. Press two for dirty. Press three for inspected. Press four for maintenance. Press five for minibar. Press zero to exit. |
| room | Room |
| confirm | Press one to confirm, or two to cancel. |
| denied | This phone cannot use this service. |
| vacant | This room must be checked in before using wake up calls. |
| unknown_room | That room was not found. Check the room phone extension. |
| invalid | That entry is invalid. |
| changed | The room or request changed. Please call again. |
| unavailable | The service is temporarily unavailable. Please try again. |
| no_wake | There is no wake up call scheduled for this room. |
| in_progress | The wake up call is already in progress. |
| already_set | This room already has a wake up call. Cancel it first to select a new time. |
| saved | Your request was saved. |
| cancelled | Your wake up call was cancelled. |
| clean | Clean |
| dirty | Dirty |
| inspected | Inspected |
| maintenance | Maintenance |

The seven weekday clips speak the weekday in the filename. The ten digit clips speak the digit from zero through nine.

To regenerate one clip, write the input to a text file and pass its absolute path as `textfile` to `flite=voice=slt:textfile=...` in FFmpeg's `lavfi` input. Set `-ar 8000 -ac 1 -c:a pcm_s16le` on the output.
