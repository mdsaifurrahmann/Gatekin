#[derive(Debug, Clone)]
pub struct BlockNotice {
    pub app_name: String,
    pub publisher: Option<String>,
}

const TIMEOUT_SECS: u32 = 120;

fn block_text(notice: &BlockNotice) -> String {
    let publisher = notice
        .publisher
        .as_deref()
        .map(|p| format!("Publisher: {p}"))
        .unwrap_or_else(|| "This file is not signed by a known publisher.".into());
    format!(
        "{} was blocked by your IT team.\n\n{publisher}\n\nIf you need it for work, ask IT to approve it.",
        notice.app_name
    )
}

#[cfg(target_os = "macos")]
fn osascript(script: &str, console: Option<(u32, String)>) -> Option<std::process::Output> {
    use std::process::Command;
    let mut command = match console {
        Some((uid, user)) if unsafe { libc::getuid() } == 0 => {
            let mut c = Command::new("/bin/launchctl");
            c.args([
                "asuser",
                &uid.to_string(),
                "/usr/bin/sudo",
                "-u",
                &user,
                "/usr/bin/osascript",
                "-e",
                script,
            ]);
            c
        }
        _ => {
            let mut c = Command::new("/usr/bin/osascript");
            c.args(["-e", script]);
            c
        }
    };
    command
        .output()
        .inspect_err(|e| tracing::warn!("osascript failed: {e}"))
        .ok()
}

#[cfg(target_os = "macos")]
fn quote(s: &str) -> String {
    format!(
        "\"{}\"",
        s.replace('\\', "\\\\")
            .replace('"', "\\\"")
            .replace('\n', "\\n")
    )
}

#[cfg(target_os = "macos")]
pub fn prompt_block(notice: &BlockNotice, console: Option<(u32, String)>) -> Option<String> {
    let script = format!(
        "display dialog {} default answer \"\" with title \"Blocked by IT\" buttons {{\"Close\", \"Request approval\"}} default button \"Request approval\" cancel button \"Close\" with icon stop giving up after {TIMEOUT_SECS}",
        quote(&format!("{}\n\nWhy do you need it?", block_text(notice)))
    );
    let output = osascript(&script, console)?;
    parse_dialog(&String::from_utf8_lossy(&output.stdout))
}

#[cfg(target_os = "macos")]
pub fn notify(title: &str, body: &str, console: Option<(u32, String)>) {
    let script = format!(
        "display notification {} with title {}",
        quote(body),
        quote(title)
    );
    let _ = osascript(&script, console);
}

#[cfg_attr(not(target_os = "macos"), allow(dead_code))]
fn parse_dialog(stdout: &str) -> Option<String> {
    if !stdout.contains("button returned:Request approval") || stdout.contains("gave up:true") {
        return None;
    }
    let reason = stdout
        .split("text returned:")
        .nth(1)
        .map(|s| s.split(", gave up:").next().unwrap_or(s).trim().to_string())
        .unwrap_or_default();
    Some(reason)
}

#[cfg(windows)]
fn message_box(title: &str, body: &str, style: u32, wait: bool) -> i32 {
    use windows_sys::Win32::System::RemoteDesktop::{
        WTSGetActiveConsoleSessionId, WTSSendMessageW,
    };
    let title: Vec<u16> = title.encode_utf16().collect();
    let body: Vec<u16> = body.encode_utf16().collect();
    let mut response = 0i32;
    unsafe {
        WTSSendMessageW(
            std::ptr::null_mut(),
            WTSGetActiveConsoleSessionId(),
            title.as_ptr(),
            (title.len() * 2) as u32,
            body.as_ptr(),
            (body.len() * 2) as u32,
            style,
            if wait { TIMEOUT_SECS } else { 0 },
            &mut response,
            i32::from(wait),
        );
    }
    response
}

#[cfg(windows)]
pub fn prompt_block(notice: &BlockNotice, _console: Option<(u32, String)>) -> Option<String> {
    const MB_YESNO: u32 = 0x4;
    const MB_ICONSTOP: u32 = 0x10;
    const MB_TOPMOST: u32 = 0x40000;
    const MB_SETFOREGROUND: u32 = 0x10000;
    const IDYES: i32 = 6;
    let body = format!(
        "{}\n\nSend an approval request to IT now?",
        block_text(notice)
    );
    (message_box(
        "Blocked by IT",
        &body,
        MB_YESNO | MB_ICONSTOP | MB_TOPMOST | MB_SETFOREGROUND,
        true,
    ) == IDYES)
        .then(String::new)
}

#[cfg(windows)]
pub fn notify(title: &str, body: &str, _console: Option<(u32, String)>) {
    const MB_ICONINFORMATION: u32 = 0x40;
    const MB_TOPMOST: u32 = 0x40000;
    message_box(title, body, MB_ICONINFORMATION | MB_TOPMOST, false);
}

#[cfg(target_os = "linux")]
pub fn prompt_block(notice: &BlockNotice, _console: Option<(u32, String)>) -> Option<String> {
    tracing::info!(app = %notice.app_name, "blocked");
    None
}

#[cfg(target_os = "linux")]
pub fn notify(title: &str, body: &str, _console: Option<(u32, String)>) {
    tracing::info!(%title, %body, "notification");
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn explains_unsigned_and_signed_blocks() {
        let unsigned = block_text(&BlockNotice {
            app_name: "SteamSetup.exe".into(),
            publisher: None,
        });
        assert!(unsigned.contains("SteamSetup.exe was blocked"));
        assert!(unsigned.contains("not signed"));

        let signed = block_text(&BlockNotice {
            app_name: "Discord".into(),
            publisher: Some("Discord, Inc.".into()),
        });
        assert!(signed.contains("Publisher: Discord, Inc."));
    }

    #[test]
    fn reads_the_dialog_answer() {
        assert_eq!(
            parse_dialog("button returned:Request approval, text returned:Client call at 3pm\n")
                .as_deref(),
            Some("Client call at 3pm")
        );
        assert_eq!(
            parse_dialog("button returned:Request approval, text returned:, gave up:false")
                .as_deref(),
            Some("")
        );
        assert_eq!(
            parse_dialog("button returned:, text returned:, gave up:true"),
            None
        );
        assert_eq!(parse_dialog(""), None);
    }
}
