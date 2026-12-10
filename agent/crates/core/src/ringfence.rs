//! Ringfencing: trusted apps may run, but not launch certain children.

use globset::{Glob, GlobSet, GlobSetBuilder};
use serde::{Deserialize, Serialize};
use std::path::Path;

/// Parent and child patterns are case-insensitive globs on the file name
/// (`winword.exe`, `microsoft *`) or, when they contain a slash, the full path.
#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct RingfenceRule {
    pub id: i64,
    pub name: String,
    pub parents: Vec<String>,
    pub children: Vec<String>,
}

pub struct Ringfence {
    rules: Vec<(i64, String, Matcher, Matcher)>,
}

struct Matcher {
    names: GlobSet,
    paths: GlobSet,
}

impl Matcher {
    fn new(patterns: &[String]) -> Self {
        let mut names = GlobSetBuilder::new();
        let mut paths = GlobSetBuilder::new();
        for pattern in patterns {
            let pattern = pattern.trim().to_lowercase();
            if pattern.is_empty() {
                continue;
            }
            let Ok(glob) = Glob::new(&pattern) else {
                continue;
            };
            if pattern.contains('/') || pattern.contains('\\') {
                paths.add(glob);
            } else {
                names.add(glob);
            }
        }
        Matcher {
            names: names.build().unwrap_or_else(|_| GlobSet::empty()),
            paths: paths.build().unwrap_or_else(|_| GlobSet::empty()),
        }
    }

    fn matches(&self, path: &Path) -> bool {
        let full = path.to_string_lossy().to_lowercase();
        // Split on both separators so Windows paths work wherever this runs.
        let name = full.rsplit(['/', '\\']).next().unwrap_or_default();
        self.names.is_match(name) || self.paths.is_match(&full)
    }
}

impl Ringfence {
    pub fn new(rules: &[RingfenceRule]) -> Self {
        Ringfence {
            rules: rules
                .iter()
                .map(|r| {
                    (
                        r.id,
                        r.name.clone(),
                        Matcher::new(&r.parents),
                        Matcher::new(&r.children),
                    )
                })
                .collect(),
        }
    }

    pub fn is_empty(&self) -> bool {
        self.rules.is_empty()
    }

    /// The rule (id, name) that forbids `parent` from launching `child`.
    pub fn violation(&self, parent: &Path, child: &Path) -> Option<(i64, &str)> {
        self.rules
            .iter()
            .find(|(_, _, parents, children)| parents.matches(parent) && children.matches(child))
            .map(|(id, name, _, _)| (*id, name.as_str()))
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn office() -> Ringfence {
        Ringfence::new(&[RingfenceRule {
            id: 7,
            name: "Office".into(),
            parents: vec![
                "winword.exe".into(),
                "Microsoft Word".into(),
                "/Applications/Microsoft Excel.app/*".into(),
            ],
            children: vec![
                "powershell.exe".into(),
                "cmd.exe".into(),
                "osascript".into(),
                "*sh".into(),
            ],
        }])
    }

    #[test]
    fn blocks_children_by_name_case_insensitively() {
        let fence = office();
        assert_eq!(
            fence.violation(
                Path::new(r"C:\Program Files\Microsoft Office\WINWORD.EXE"),
                Path::new(r"C:\Windows\System32\WindowsPowerShell\v1.0\PowerShell.exe")
            ),
            Some((7, "Office"))
        );
        assert_eq!(
            fence.violation(
                Path::new("/Applications/Microsoft Word.app/Contents/MacOS/Microsoft Word"),
                Path::new("/bin/zsh")
            ),
            Some((7, "Office"))
        );
    }

    #[test]
    fn matches_parents_by_path_and_leaves_others_alone() {
        let fence = office();
        assert!(
            fence
                .violation(
                    Path::new("/applications/microsoft excel.app/Contents/MacOS/Microsoft Excel"),
                    Path::new("/usr/bin/osascript")
                )
                .is_some()
        );
        assert_eq!(
            fence.violation(
                Path::new("/Applications/Safari.app/Contents/MacOS/Safari"),
                Path::new("/bin/zsh")
            ),
            None
        );
        assert_eq!(
            fence.violation(
                Path::new("/Applications/Microsoft Word.app/Contents/MacOS/Microsoft Word"),
                Path::new("/usr/bin/open")
            ),
            None
        );
    }
}
