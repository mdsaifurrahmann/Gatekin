use hmac::{Hmac, Mac};
use sha2::{Digest, Sha256};

pub fn canonical(method: &str, path: &str, timestamp: &str, nonce: &str, body: &[u8]) -> String {
    format!(
        "{}\n{}\n{}\n{}\n{}",
        method.to_uppercase(),
        path,
        timestamp,
        nonce,
        hex::encode(Sha256::digest(body))
    )
}

pub fn sign(
    secret: &str,
    method: &str,
    path: &str,
    timestamp: &str,
    nonce: &str,
    body: &[u8],
) -> String {
    let mut mac = Hmac::<Sha256>::new_from_slice(secret.as_bytes())
        .unwrap_or_else(|_| unreachable!("HMAC accepts keys of any size"));
    mac.update(canonical(method, path, timestamp, nonce, body).as_bytes());
    hex::encode(mac.finalize().into_bytes())
}

pub fn uninstall_code(secret: &str) -> String {
    let mut mac = Hmac::<Sha256>::new_from_slice(secret.as_bytes())
        .unwrap_or_else(|_| unreachable!("HMAC accepts keys of any size"));
    mac.update(b"gatekin-uninstall");
    let hex = hex::encode_upper(&mac.finalize().into_bytes()[..6]);
    format!("{}-{}-{}", &hex[0..4], &hex[4..8], &hex[8..12])
}

pub fn check_uninstall_code(secret: &str, input: &str) -> bool {
    !input.trim().is_empty() && normalize(input) == normalize(&uninstall_code(secret))
}

/// Unlock lengths, in minutes, that a break-glass response can grant.
pub const UNLOCK_MINUTES: [u32; 5] = [15, 30, 60, 120, 240];

const CHALLENGE_ALPHABET: &[u8] = b"ABCDEFGHJKLMNPQRSTUVWXYZ23456789";

fn normalize(input: &str) -> String {
    input
        .chars()
        .filter(char::is_ascii_alphanumeric)
        .collect::<String>()
        .to_uppercase()
}

/// A fresh challenge such as `K7QF-2M9X` for the person at the computer to
/// read out to IT.
pub fn new_challenge() -> String {
    let bytes = uuid::Uuid::new_v4().into_bytes();
    let chars: String = bytes[..8]
        .iter()
        .map(|b| CHALLENGE_ALPHABET[usize::from(*b) % CHALLENGE_ALPHABET.len()] as char)
        .collect();
    format!("{}-{}", &chars[..4], &chars[4..])
}

/// The response IT reads back to unlock enforcement for `minutes`.
pub fn unlock_response(secret: &str, challenge: &str, minutes: u32) -> String {
    let mut mac = Hmac::<Sha256>::new_from_slice(secret.as_bytes())
        .unwrap_or_else(|_| unreachable!("HMAC accepts keys of any size"));
    mac.update(format!("gatekin-unlock\n{}\n{minutes}", normalize(challenge)).as_bytes());
    let hex = hex::encode_upper(&mac.finalize().into_bytes()[..6]);
    format!("{}-{}-{}", &hex[0..4], &hex[4..8], &hex[8..12])
}

/// The unlock length a response grants for this challenge, if it is valid.
pub fn check_unlock_response(secret: &str, challenge: &str, input: &str) -> Option<u32> {
    let given = normalize(input);
    if given.is_empty() {
        return None;
    }
    UNLOCK_MINUTES
        .into_iter()
        .find(|m| normalize(&unlock_response(secret, challenge, *m)) == given)
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn derives_the_same_unlock_response_as_the_server() {
        assert_eq!(unlock_response("secret", "ABCD-2345", 30), "1509-38B8-2471");
        assert_eq!(
            unlock_response("secret", "abcd-2345", 30),
            unlock_response("secret", "ABCD2345", 30)
        );
        let code = unlock_response("secret", "ABCD-2345", 60);
        assert_eq!(
            check_unlock_response("secret", "ABCD-2345", &code.to_lowercase()),
            Some(60)
        );
        assert_eq!(check_unlock_response("secret", "ABCD-2346", &code), None);
        assert_eq!(check_unlock_response("other", "ABCD-2345", &code), None);
        assert_eq!(check_unlock_response("secret", "ABCD-2345", ""), None);
    }

    #[test]
    fn challenges_use_unambiguous_characters() {
        let c = new_challenge();
        assert_eq!(c.len(), 9);
        assert!(
            c.chars()
                .filter(|ch| *ch != '-')
                .all(|ch| CHALLENGE_ALPHABET.contains(&(ch as u8)))
        );
        assert_ne!(new_challenge(), new_challenge());
    }

    #[test]
    fn derives_the_same_uninstall_code_as_the_server() {
        assert_eq!(uninstall_code("secret"), "D4C5-2911-41C9");
        assert!(check_uninstall_code(
            "secret",
            &uninstall_code("secret").to_lowercase().replace('-', " ")
        ));
        assert!(!check_uninstall_code("secret", ""));
        assert!(!check_uninstall_code("other", &uninstall_code("secret")));
    }

    #[test]
    fn matches_the_server_test_vector() {
        assert_eq!(
            sign(
                "secret",
                "post",
                "/api/agent/v1/sync",
                "1765238400",
                "nonce-123",
                b"{}"
            ),
            "304ef7db119e7c6c480f7a4076eb84926ac70ad8c5f075d1cda00274d40206dc"
        );
    }
}
