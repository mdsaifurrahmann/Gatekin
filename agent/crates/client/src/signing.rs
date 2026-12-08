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
    let normalize = |s: &str| {
        s.chars()
            .filter(char::is_ascii_alphanumeric)
            .collect::<String>()
            .to_uppercase()
    };
    !input.trim().is_empty() && normalize(input) == normalize(&uninstall_code(secret))
}

#[cfg(test)]
mod tests {
    use super::*;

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
