use base64::Engine;
use base64::engine::general_purpose::STANDARD;
use ed25519_dalek::{Signature, Verifier, VerifyingKey};
use serde::{Deserialize, Serialize};
use sha2::{Digest, Sha256};

use crate::policy::Policy;

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct SignedBundle {
    pub payload: String,
    pub signature: String,
    pub hash: String,
}

#[derive(Debug, thiserror::Error, PartialEq, Eq)]
pub enum BundleError {
    #[error("bundle is not valid base64")]
    Encoding,
    #[error("server public key is invalid")]
    Key,
    #[error("bundle signature does not verify")]
    Signature,
    #[error("bundle hash does not match its payload")]
    Hash,
    #[error("bundle payload is not a valid policy: {0}")]
    Payload(String),
    #[error("bundle was issued for computer {0}")]
    WrongComputer(String),
}

impl SignedBundle {
    pub fn verify(&self, public_key_b64: &str, computer: &str) -> Result<Policy, BundleError> {
        let key_bytes: [u8; 32] = STANDARD
            .decode(public_key_b64)
            .map_err(|_| BundleError::Key)?
            .try_into()
            .map_err(|_| BundleError::Key)?;
        let key = VerifyingKey::from_bytes(&key_bytes).map_err(|_| BundleError::Key)?;

        let payload = STANDARD
            .decode(&self.payload)
            .map_err(|_| BundleError::Encoding)?;
        let signature_bytes: [u8; 64] = STANDARD
            .decode(&self.signature)
            .map_err(|_| BundleError::Encoding)?
            .try_into()
            .map_err(|_| BundleError::Signature)?;

        key.verify(&payload, &Signature::from_bytes(&signature_bytes))
            .map_err(|_| BundleError::Signature)?;

        if hex::encode(Sha256::digest(&payload)) != self.hash {
            return Err(BundleError::Hash);
        }

        let policy: Policy =
            serde_json::from_slice(&payload).map_err(|e| BundleError::Payload(e.to_string()))?;

        if policy.computer != computer {
            return Err(BundleError::WrongComputer(policy.computer));
        }

        Ok(policy)
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use ed25519_dalek::{Signer, SigningKey};

    fn sign(key: &SigningKey, payload: &str) -> SignedBundle {
        SignedBundle {
            payload: STANDARD.encode(payload),
            signature: STANDARD.encode(key.sign(payload.as_bytes()).to_bytes()),
            hash: hex::encode(Sha256::digest(payload.as_bytes())),
        }
    }

    fn setup() -> (SigningKey, String) {
        keypair(7)
    }

    fn keypair(seed: u8) -> (SigningKey, String) {
        let key = SigningKey::from_bytes(&[seed; 32]);
        let public = STANDARD.encode(key.verifying_key().to_bytes());
        (key, public)
    }

    const PAYLOAD: &str = r#"{"v":1,"computer":"c-1","mode":"secure","rules":[{"id":7,"scope":"global","matcher":"sha256","value":"ab","signer":null,"effect":"allow","expires_at":"2030-01-01T00:00:00Z"}]}"#;

    #[test]
    fn verifies_and_parses_a_server_bundle() {
        let (key, public) = setup();
        let policy = sign(&key, PAYLOAD)
            .verify(&public, "c-1")
            .expect("valid bundle");

        assert_eq!(policy.rules.len(), 1);
        assert_eq!(policy.rules[0].id, 7);
    }

    #[test]
    fn rejects_a_tampered_payload() {
        let (key, public) = setup();
        let mut bundle = sign(&key, PAYLOAD);
        bundle.payload = STANDARD.encode(PAYLOAD.replace("secure", "learning"));

        assert_eq!(bundle.verify(&public, "c-1"), Err(BundleError::Signature));
    }

    #[test]
    fn rejects_a_bundle_signed_by_another_key() {
        let (key, _) = setup();
        let (_, other_public) = keypair(8);

        assert_eq!(
            sign(&key, PAYLOAD).verify(&other_public, "c-1"),
            Err(BundleError::Signature)
        );
    }

    #[test]
    fn rejects_a_bundle_for_another_computer() {
        let (key, public) = setup();

        assert_eq!(
            sign(&key, PAYLOAD).verify(&public, "c-2"),
            Err(BundleError::WrongComputer("c-1".into()))
        );
    }

    #[test]
    fn rejects_a_wrong_hash() {
        let (key, public) = setup();
        let mut bundle = sign(&key, PAYLOAD);
        bundle.hash = "00".into();

        assert_eq!(bundle.verify(&public, "c-1"), Err(BundleError::Hash));
    }
}
