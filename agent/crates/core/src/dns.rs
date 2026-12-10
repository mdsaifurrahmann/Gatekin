//! Just enough DNS to read a query's name and answer it with NXDOMAIN.

/// The first question of a query: lowercase name and where the question ends.
#[derive(Debug, PartialEq, Eq)]
pub struct Question {
    pub name: String,
    pub qtype: u16,
    pub end: usize,
}

pub fn parse_query(packet: &[u8]) -> Option<Question> {
    if packet.len() < 12 || packet[2] & 0x80 != 0 {
        return None;
    }
    let qdcount = u16::from_be_bytes([packet[4], packet[5]]);
    if qdcount == 0 {
        return None;
    }
    let mut pos = 12;
    let mut labels = Vec::new();
    loop {
        let len = *packet.get(pos)? as usize;
        pos += 1;
        if len == 0 {
            break;
        }
        // Compression pointers never appear in a query's first question.
        if len & 0xC0 != 0 || labels.len() > 127 {
            return None;
        }
        let label = packet.get(pos..pos + len)?;
        labels.push(String::from_utf8_lossy(label).to_ascii_lowercase());
        pos += len;
    }
    let qtype = u16::from_be_bytes([*packet.get(pos)?, *packet.get(pos + 1)?]);
    packet.get(pos + 3)?;
    Some(Question {
        name: labels.join("."),
        qtype,
        end: pos + 4,
    })
}

/// An NXDOMAIN answer to `query`, echoing its id and first question.
pub fn nxdomain(query: &[u8], question: &Question) -> Vec<u8> {
    let mut out = Vec::with_capacity(question.end);
    out.extend_from_slice(&query[0..2]);
    // QR=1, keep opcode and RD; RA=1, RCODE=3.
    out.push(0x80 | (query[2] & 0x79));
    out.push(0x80 | 0x03);
    out.extend_from_slice(&[0, 1, 0, 0, 0, 0, 0, 0]);
    out.extend_from_slice(&query[12..question.end]);
    out
}

/// Whether `name` or any parent domain is in `blocked`.
pub fn is_blocked(name: &str, blocked: &std::collections::HashSet<String>) -> Option<String> {
    let name = name.trim_end_matches('.');
    let mut candidate = name;
    loop {
        if blocked.contains(candidate) {
            return Some(candidate.to_string());
        }
        match candidate.split_once('.') {
            Some((_, parent)) if parent.contains('.') || blocked.contains(parent) => {
                candidate = parent;
            }
            _ => return None,
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::collections::HashSet;

    fn query(name: &str) -> Vec<u8> {
        let mut q = vec![0xAB, 0xCD, 0x01, 0x00, 0, 1, 0, 0, 0, 0, 0, 0];
        for label in name.split('.') {
            q.push(label.len() as u8);
            q.extend_from_slice(label.as_bytes());
        }
        q.extend_from_slice(&[0, 0, 1, 0, 1]);
        q
    }

    #[test]
    fn reads_the_question() {
        let q = query("WWW.Example.com");
        let question = parse_query(&q);
        assert_eq!(
            question,
            Some(Question {
                name: "www.example.com".into(),
                qtype: 1,
                end: q.len()
            })
        );
        assert_eq!(parse_query(&q[..14]), None);
        assert_eq!(parse_query(&[0; 4]), None);
    }

    #[test]
    fn answers_nxdomain_with_the_same_id_and_question() -> Result<(), &'static str> {
        let q = query("bad.test");
        let question = parse_query(&q).ok_or("no question")?;
        let answer = nxdomain(&q, &question);
        assert_eq!(&answer[0..2], &[0xAB, 0xCD]);
        assert_eq!(answer[2] & 0x80, 0x80);
        assert_eq!(answer[3] & 0x0F, 3);
        assert_eq!(&answer[12..], &q[12..]);
        Ok(())
    }

    #[test]
    fn blocks_domains_and_their_subdomains() {
        let blocked: HashSet<String> = ["facebook.com".to_string()].into();
        assert_eq!(
            is_blocked("facebook.com", &blocked).as_deref(),
            Some("facebook.com")
        );
        assert_eq!(
            is_blocked("m.www.facebook.com.", &blocked).as_deref(),
            Some("facebook.com")
        );
        assert_eq!(is_blocked("notfacebook.com", &blocked), None);
        assert_eq!(is_blocked("com", &blocked), None);
    }
}
