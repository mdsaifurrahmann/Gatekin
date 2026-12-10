//! Verification of signed agent releases.

use base64::Engine;
use base64::engine::general_purpose::STANDARD;
use ed25519_dalek::{Signature, Verifier, VerifyingKey};

#[derive(Debug, thiserror::Error, PartialEq, Eq)]
pub enum ReleaseError {
    #[error("release key is not configured in this build")]
    NoKey,
    #[error("release key is invalid")]
    Key,
    #[error("release signature is malformed")]
    Encoding,
    #[error("release signature does not verify")]
    Signature,
    #[error("downloaded file does not match the announced hash")]
    Hash,
    #[error("release is for {0}, not this computer")]
    Platform(String),
}

/// The exact bytes the release key signs; the server builds the same string.
pub fn message(version: &str, platform: &str, sha256: &str) -> String {
    format!("gatekin-release\n{version}\n{platform}\n{sha256}")
}

/// This build's platform, such as `macos-aarch64` or `windows-x86_64`.
pub fn platform() -> String {
    format!("{}-{}", std::env::consts::OS, std::env::consts::ARCH)
}

pub struct Release<'a> {
    pub version: &'a str,
    pub platform: &'a str,
    pub sha256: &'a str,
    pub signature: &'a str,
}

/// Check a downloaded release: right platform, the file hash matches the
/// announced one, and the release key signed version, platform and hash.
pub fn verify(
    public_key_b64: Option<&str>,
    release: &Release<'_>,
    file_sha256: &str,
) -> Result<(), ReleaseError> {
    let key_b64 = public_key_b64
        .filter(|k| !k.is_empty())
        .ok_or(ReleaseError::NoKey)?;
    if release.platform != platform() {
        return Err(ReleaseError::Platform(release.platform.to_string()));
    }
    if !file_sha256.eq_ignore_ascii_case(release.sha256) {
        return Err(ReleaseError::Hash);
    }
    let key_bytes: [u8; 32] = STANDARD
        .decode(key_b64)
        .map_err(|_| ReleaseError::Key)?
        .try_into()
        .map_err(|_| ReleaseError::Key)?;
    let key = VerifyingKey::from_bytes(&key_bytes).map_err(|_| ReleaseError::Key)?;
    let signature: [u8; 64] = STANDARD
        .decode(release.signature)
        .map_err(|_| ReleaseError::Encoding)?
        .try_into()
        .map_err(|_| ReleaseError::Encoding)?;
    key.verify(
        message(release.version, release.platform, release.sha256).as_bytes(),
        &Signature::from_bytes(&signature),
    )
    .map_err(|_| ReleaseError::Signature)
}

#[cfg(test)]
mod tests {
    use super::*;
    use ed25519_dalek::{Signer, SigningKey};

    fn signed(key: &SigningKey, version: &str, sha: &str) -> (String, String) {
        let platform = platform();
        let sig = key.sign(message(version, &platform, sha).as_bytes());
        (platform, STANDARD.encode(sig.to_bytes()))
    }

    #[test]
    fn accepts_a_release_signed_by_the_key() {
        let key = SigningKey::from_bytes(&[3; 32]);
        let public = STANDARD.encode(key.verifying_key().to_bytes());
        let (platform, signature) = signed(&key, "0.2.0", "ab");
        let release = Release {
            version: "0.2.0",
            platform: &platform,
            sha256: "ab",
            signature: &signature,
        };

        assert_eq!(verify(Some(&public), &release, "AB"), Ok(()));
        assert_eq!(
            verify(Some(&public), &release, "cd"),
            Err(ReleaseError::Hash)
        );
        assert_eq!(verify(None, &release, "ab"), Err(ReleaseError::NoKey));
    }

    #[test]
    fn rejects_other_keys_versions_and_platforms() {
        let key = SigningKey::from_bytes(&[3; 32]);
        let other = STANDARD.encode(SigningKey::from_bytes(&[4; 32]).verifying_key().to_bytes());
        let public = STANDARD.encode(key.verifying_key().to_bytes());
        let (platform, signature) = signed(&key, "0.2.0", "ab");

        let release = Release {
            version: "0.2.0",
            platform: &platform,
            sha256: "ab",
            signature: &signature,
        };
        assert_eq!(
            verify(Some(&other), &release, "ab"),
            Err(ReleaseError::Signature)
        );

        let bumped = Release {
            version: "9.9.9",
            ..release
        };
        assert_eq!(
            verify(Some(&public), &bumped, "ab"),
            Err(ReleaseError::Signature)
        );

        let foreign = Release {
            version: "0.2.0",
            platform: "plan9-mips",
            sha256: "ab",
            signature: &signature,
        };
        assert_eq!(
            verify(Some(&public), &foreign, "ab"),
            Err(ReleaseError::Platform("plan9-mips".into()))
        );
    }
}
