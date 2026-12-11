use globset::GlobBuilder;
use jiff::Timestamp;
use serde::Serialize;

use crate::identity::Identity;
use crate::policy::{Effect, Matcher, Mode, Policy, Rule};

#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize)]
#[serde(rename_all = "lowercase")]
pub enum Action {
    Allowed,
    Blocked,
    Learned,
}

#[derive(Debug, Clone, PartialEq, Eq)]
pub struct Verdict {
    pub action: Action,
    pub rule_id: Option<i64>,
    pub would_block: bool,
}

impl Verdict {
    pub fn should_kill(&self) -> bool {
        self.action == Action::Blocked
    }
}

fn first_hit<'a>(policy: &'a Policy, identity: &Identity, now: Timestamp) -> Option<&'a Rule> {
    policy
        .rules
        .iter()
        .filter(|rule| rule.is_active(now))
        .find(|rule| matches(rule, identity))
}

/// The elevate rule that lets this file run with admin rights right now, if any.
/// Only the most specific matching rule counts, so a deny always wins.
pub fn elevation(policy: &Policy, identity: &Identity, now: Timestamp) -> Option<i64> {
    first_hit(policy, identity, now)
        .filter(|rule| rule.effect == Effect::Elevate)
        .map(|rule| rule.id)
}

pub fn evaluate(policy: &Policy, identity: &Identity, now: Timestamp) -> Verdict {
    let hit = first_hit(policy, identity, now);

    match (hit, policy.mode) {
        (Some(rule), _) if matches!(rule.effect, Effect::Allow | Effect::Elevate) => Verdict {
            action: Action::Allowed,
            rule_id: Some(rule.id),
            would_block: false,
        },
        (Some(rule), Mode::Secure) => Verdict {
            action: Action::Blocked,
            rule_id: Some(rule.id),
            would_block: true,
        },
        (Some(rule), _) => Verdict {
            action: Action::Allowed,
            rule_id: Some(rule.id),
            would_block: true,
        },
        (None, Mode::Secure) => Verdict {
            action: Action::Blocked,
            rule_id: None,
            would_block: true,
        },
        (None, Mode::Monitor) => Verdict {
            action: Action::Allowed,
            rule_id: None,
            would_block: true,
        },
        (None, Mode::Learning | Mode::Installation) => Verdict {
            action: Action::Learned,
            rule_id: None,
            would_block: false,
        },
    }
}

fn matches(rule: &Rule, identity: &Identity) -> bool {
    match rule.matcher {
        Matcher::Sha256 => rule.value.eq_ignore_ascii_case(&identity.sha256),
        Matcher::Publisher => identity.matches_publisher(&rule.value),
        Matcher::Path => {
            path_matches(&rule.value, &identity.path.to_string_lossy())
                && rule
                    .signer
                    .as_deref()
                    .is_none_or(|signer| identity.matches_publisher(signer))
        }
    }
}

fn path_matches(pattern: &str, path: &str) -> bool {
    let windows = cfg!(windows) || path.contains('\\');
    let normalize = |s: &str| {
        if windows {
            s.replace('\\', "/")
        } else {
            s.to_string()
        }
    };

    GlobBuilder::new(&normalize(pattern))
        .case_insensitive(true)
        .literal_separator(true)
        .build()
        .map(|glob| glob.compile_matcher().is_match(normalize(path)))
        .unwrap_or(false)
}

#[cfg(test)]
mod tests {
    use super::*;

    fn now() -> Timestamp {
        Timestamp::from_second(1_796_817_600).expect("valid timestamp")
    }

    fn identity(path: &str, sha: &str, team: Option<&str>) -> Identity {
        Identity {
            path: path.into(),
            sha256: sha.into(),
            publisher: None,
            team_id: team.map(Into::into),
        }
    }

    fn rule(id: i64, matcher: Matcher, value: &str, effect: Effect) -> Rule {
        Rule {
            id,
            scope: "global".into(),
            matcher,
            value: value.into(),
            signer: None,
            effect,
            expires_at: None,
        }
    }

    fn policy(mode: Mode, rules: Vec<Rule>) -> Policy {
        Policy {
            v: 1,
            computer: "c".into(),
            mode,
            rules,
            web: Default::default(),
            storage: Default::default(),
            ringfence: Vec::new(),
            network_block: Vec::new(),
            wdac: Default::default(),
        }
    }

    #[test]
    fn secure_mode_denies_unknown_software() {
        let verdict = evaluate(
            &policy(Mode::Secure, vec![]),
            &identity("/tmp/x", "aa", None),
            now(),
        );
        assert_eq!(verdict.action, Action::Blocked);
        assert!(verdict.should_kill());
    }

    #[test]
    fn learning_and_installation_modes_learn_unknown_software() {
        for mode in [Mode::Learning, Mode::Installation] {
            let verdict = evaluate(
                &policy(mode, vec![]),
                &identity("/tmp/x", "aa", None),
                now(),
            );
            assert_eq!(verdict.action, Action::Learned);
        }
    }

    #[test]
    fn monitor_mode_allows_but_flags_what_would_be_blocked() {
        let verdict = evaluate(
            &policy(Mode::Monitor, vec![]),
            &identity("/tmp/x", "aa", None),
            now(),
        );
        assert_eq!(verdict.action, Action::Allowed);
        assert!(verdict.would_block);
    }

    #[test]
    fn first_matching_rule_wins() {
        let p = policy(
            Mode::Secure,
            vec![
                rule(1, Matcher::Sha256, "AA", Effect::Deny),
                rule(2, Matcher::Publisher, "TEAM1", Effect::Allow),
            ],
        );
        let verdict = evaluate(&p, &identity("/tmp/x", "aa", Some("TEAM1")), now());
        assert_eq!(verdict.action, Action::Blocked);
        assert_eq!(verdict.rule_id, Some(1));
    }

    #[test]
    fn expired_rules_are_ignored() {
        let mut allow = rule(1, Matcher::Sha256, "aa", Effect::Allow);
        allow.expires_at = Some(now() - jiff::SignedDuration::from_mins(1));
        let verdict = evaluate(
            &policy(Mode::Secure, vec![allow]),
            &identity("/tmp/x", "aa", None),
            now(),
        );
        assert_eq!(verdict.action, Action::Blocked);
    }

    #[test]
    fn path_rules_require_the_signer_when_set() {
        let mut allow = rule(
            1,
            Matcher::Path,
            "/Applications/Slack.app/**",
            Effect::Allow,
        );
        allow.signer = Some("BQR82RBBHL".into());
        let p = policy(Mode::Secure, vec![allow]);
        let path = "/Applications/Slack.app/Contents/MacOS/Slack";

        assert_eq!(
            evaluate(&p, &identity(path, "aa", Some("BQR82RBBHL")), now()).action,
            Action::Allowed
        );
        assert_eq!(
            evaluate(&p, &identity(path, "aa", Some("EVIL")), now()).action,
            Action::Blocked
        );
        assert_eq!(
            evaluate(&p, &identity("/tmp/Slack", "aa", Some("BQR82RBBHL")), now()).action,
            Action::Blocked
        );
    }

    #[test]
    fn windows_paths_match_case_insensitively() {
        let p = policy(
            Mode::Secure,
            vec![rule(
                1,
                Matcher::Path,
                "C:\\Program Files\\Tally\\**",
                Effect::Allow,
            )],
        );
        let verdict = evaluate(
            &p,
            &identity("c:\\program files\\tally\\tally.exe", "aa", None),
            now(),
        );
        assert_eq!(verdict.action, Action::Allowed);
    }

    #[test]
    fn single_star_does_not_cross_directories() {
        let p = policy(
            Mode::Secure,
            vec![rule(1, Matcher::Path, "/opt/tools/*", Effect::Allow)],
        );
        assert_eq!(
            evaluate(&p, &identity("/opt/tools/a", "aa", None), now()).action,
            Action::Allowed
        );
        assert_eq!(
            evaluate(&p, &identity("/opt/tools/sub/a", "aa", None), now()).action,
            Action::Blocked
        );
    }

    #[test]
    fn preset_globs_match_file_names_in_any_case_and_folder() {
        let p = policy(
            Mode::Secure,
            vec![rule(
                1,
                Matcher::Path,
                "**/{*keygen*,*keygen*/**}",
                Effect::Deny,
            )],
        );
        for path in [
            "/Users/nadia/Downloads/Office-KeyGen.app/Contents/MacOS/run",
            "C:\\Users\\nadia\\Downloads\\Adobe_Keygen.exe",
        ] {
            assert_eq!(
                evaluate(&p, &identity(path, "aa", None), now()).rule_id,
                Some(1),
                "{path}"
            );
        }
    }

    #[test]
    fn elevation_needs_an_active_elevate_rule_that_ranks_first() {
        let tool = identity("/usr/local/bin/tool", "ab", None);
        let mut p = policy(
            Mode::Secure,
            vec![rule(5, Matcher::Sha256, "ab", Effect::Elevate)],
        );
        assert_eq!(elevation(&p, &tool, now()), Some(5));
        assert_eq!(evaluate(&p, &tool, now()).action, Action::Allowed);

        p.rules
            .insert(0, rule(4, Matcher::Sha256, "ab", Effect::Deny));
        assert_eq!(elevation(&p, &tool, now()), None);

        let mut expired = rule(6, Matcher::Sha256, "ab", Effect::Elevate);
        expired.expires_at = Some(Timestamp::from_second(1_796_817_000).expect("valid timestamp"));
        let p = policy(
            Mode::Secure,
            vec![expired, rule(7, Matcher::Sha256, "ab", Effect::Allow)],
        );
        assert_eq!(elevation(&p, &tool, now()), None);
        assert_eq!(elevation(&p, &identity("/x", "cd", None), now()), None);
    }
}
