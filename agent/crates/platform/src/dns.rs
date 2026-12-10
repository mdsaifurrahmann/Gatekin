//! System DNS settings: point the computer at the local Gatekin resolver and
//! hand the original servers back.

use serde::{Deserialize, Serialize};
use std::net::{IpAddr, SocketAddr};

/// Where the resolver listens. Debug builds honour `GATEKIN_DNS_ADDR` so the
/// E2E run can use a high port without root and without touching system DNS.
pub fn resolver_addr() -> SocketAddr {
    resolver_override().unwrap_or_else(|| SocketAddr::from(([127, 0, 0, 1], 53)))
}

/// Set when a debug build runs the resolver on a test address.
pub fn resolver_override() -> Option<SocketAddr> {
    if cfg!(debug_assertions) {
        std::env::var("GATEKIN_DNS_ADDR").ok()?.parse().ok()
    } else {
        None
    }
}

/// Per-interface DNS as it was before Gatekin took over. An empty list means
/// the interface took its servers from DHCP.
#[derive(Debug, Clone, Default, PartialEq, Eq, Serialize, Deserialize)]
pub struct SavedDns {
    pub interfaces: Vec<(String, Vec<String>)>,
}

/// The servers to forward to: debug override, then manual servers the user
/// had, then the ones the network hands out right now.
pub fn upstreams(saved: &SavedDns) -> Vec<SocketAddr> {
    if cfg!(debug_assertions)
        && let Ok(list) = std::env::var("GATEKIN_DNS_UPSTREAM")
    {
        return parse_servers(list.split(','));
    }
    let manual = parse_servers(
        saved
            .interfaces
            .iter()
            .flat_map(|(_, s)| s.iter().map(String::as_str)),
    );
    if !manual.is_empty() {
        return manual;
    }
    parse_servers(imp::network_servers().iter().map(String::as_str))
}

pub fn parse_servers<'a>(list: impl Iterator<Item = &'a str>) -> Vec<SocketAddr> {
    let mut out = Vec::new();
    for item in list {
        let Ok(ip) = item.trim().parse::<IpAddr>() else {
            continue;
        };
        if ip.is_loopback() || ip.is_unspecified() {
            continue;
        }
        let addr = SocketAddr::new(ip, 53);
        if !out.contains(&addr) {
            out.push(addr);
        }
    }
    out
}

pub use imp::{point_to_resolver, restore};

#[cfg(target_os = "macos")]
mod imp {
    use super::SavedDns;
    use anyhow::Result;
    use std::process::Command;

    fn networksetup(args: &[&str]) -> Option<String> {
        let out = Command::new("/usr/sbin/networksetup")
            .args(args)
            .output()
            .ok()?;
        out.status
            .success()
            .then(|| String::from_utf8_lossy(&out.stdout).into_owned())
    }

    fn services() -> Vec<String> {
        networksetup(&["-listallnetworkservices"])
            .unwrap_or_default()
            .lines()
            .skip(1)
            .filter(|l| !l.starts_with('*') && !l.trim().is_empty())
            .map(String::from)
            .collect()
    }

    fn servers(service: &str) -> Vec<String> {
        networksetup(&["-getdnsservers", service])
            .unwrap_or_default()
            .lines()
            .filter(|l| l.parse::<std::net::IpAddr>().is_ok())
            .map(String::from)
            .collect()
    }

    /// Save every service's DNS and point it at 127.0.0.1. Returns what was
    /// saved, or `None` when every service already points at the resolver.
    pub fn point_to_resolver(saved: Option<&SavedDns>) -> Result<Option<SavedDns>> {
        let mut changed = false;
        let mut result = saved.cloned().unwrap_or_default();
        for service in services() {
            let current = servers(&service);
            if current == ["127.0.0.1"] {
                continue;
            }
            result.interfaces.retain(|(name, _)| name != &service);
            result.interfaces.push((service.clone(), current));
            networksetup(&["-setdnsservers", &service, "127.0.0.1"]);
            changed = true;
        }
        if changed {
            super::super::web::flush_dns();
        }
        Ok(changed.then_some(result))
    }

    pub fn restore(saved: &SavedDns) -> Result<()> {
        for service in services() {
            let original = saved
                .interfaces
                .iter()
                .find(|(name, _)| name == &service)
                .map(|(_, s)| s.clone())
                .unwrap_or_default();
            let mut args = vec!["-setdnsservers", service.as_str()];
            if original.is_empty() {
                args.push("Empty");
            } else {
                args.extend(original.iter().map(String::as_str));
            }
            networksetup(&args);
        }
        super::super::web::flush_dns();
        Ok(())
    }

    /// DHCP-provided servers of the interface carrying the default route.
    pub fn network_servers() -> Vec<String> {
        let route = Command::new("/sbin/route")
            .args(["-n", "get", "default"])
            .output()
            .map(|o| String::from_utf8_lossy(&o.stdout).into_owned())
            .unwrap_or_default();
        let Some(iface) = route
            .lines()
            .find_map(|l| l.trim().strip_prefix("interface:"))
            .map(str::trim)
        else {
            return Vec::new();
        };
        let packet = Command::new("/usr/sbin/ipconfig")
            .args(["getpacket", iface])
            .output()
            .map(|o| String::from_utf8_lossy(&o.stdout).into_owned())
            .unwrap_or_default();
        parse_dhcp_packet(&packet)
    }

    /// `domain_name_server (ip_mult): {192.168.1.1, 1.1.1.1}`
    pub fn parse_dhcp_packet(packet: &str) -> Vec<String> {
        packet
            .lines()
            .find(|l| l.starts_with("domain_name_server"))
            .and_then(|l| l.split_once('{'))
            .map(|(_, rest)| {
                rest.trim_end_matches('}')
                    .split(',')
                    .map(|s| s.trim().to_string())
                    .filter(|s| !s.is_empty())
                    .collect()
            })
            .unwrap_or_default()
    }
}

#[cfg(windows)]
mod imp {
    use super::SavedDns;
    use anyhow::Result;
    use std::process::Command;
    use winreg::RegKey;
    use winreg::enums::{HKEY_LOCAL_MACHINE, KEY_READ};

    const INTERFACES: &str = r"SYSTEM\CurrentControlSet\Services\Tcpip\Parameters\Interfaces";

    fn powershell(script: &str) -> Option<String> {
        let out = Command::new("powershell.exe")
            .args(["-NoProfile", "-NonInteractive", "-Command", script])
            .output()
            .ok()?;
        out.status
            .success()
            .then(|| String::from_utf8_lossy(&out.stdout).into_owned())
    }

    /// `(index, guid, current servers)` for every connected adapter.
    fn interfaces() -> Vec<(String, String, Vec<String>)> {
        powershell(
            "Get-NetAdapter | Where-Object Status -eq 'Up' | ForEach-Object { $s = (Get-DnsClientServerAddress -InterfaceIndex $_.ifIndex -AddressFamily IPv4).ServerAddresses -join ','; \"$($_.ifIndex)|$($_.InterfaceGuid)|$s\" }",
        )
        .unwrap_or_default()
        .lines()
        .filter_map(|l| {
            let mut parts = l.trim().splitn(3, '|');
            Some((
                parts.next()?.to_string(),
                parts.next()?.to_string(),
                parts
                    .next()
                    .unwrap_or_default()
                    .split(',')
                    .filter(|x| !x.is_empty())
                    .map(String::from)
                    .collect(),
            ))
        })
        .collect()
    }

    fn registry_servers(guid: &str, value: &str) -> Vec<String> {
        RegKey::predef(HKEY_LOCAL_MACHINE)
            .open_subkey_with_flags(format!(r"{INTERFACES}\{guid}"), KEY_READ)
            .and_then(|k| k.get_value::<String, _>(value))
            .unwrap_or_default()
            .split([' ', ','])
            .filter(|s| !s.is_empty())
            .map(String::from)
            .collect()
    }

    pub fn point_to_resolver(saved: Option<&SavedDns>) -> Result<Option<SavedDns>> {
        let mut changed = false;
        let mut result = saved.cloned().unwrap_or_default();
        for (index, guid, current) in interfaces() {
            if current == ["127.0.0.1"] {
                continue;
            }
            result.interfaces.retain(|(name, _)| name != &index);
            // NameServer holds static servers only; empty means DHCP.
            result
                .interfaces
                .push((index.clone(), registry_servers(&guid, "NameServer")));
            powershell(&format!(
                "Set-DnsClientServerAddress -InterfaceIndex {index} -ServerAddresses 127.0.0.1"
            ));
            changed = true;
        }
        if changed {
            super::super::web::flush_dns();
        }
        Ok(changed.then_some(result))
    }

    pub fn restore(saved: &SavedDns) -> Result<()> {
        for (index, servers) in &saved.interfaces {
            let script = if servers.is_empty() {
                format!("Set-DnsClientServerAddress -InterfaceIndex {index} -ResetServerAddresses")
            } else {
                format!(
                    "Set-DnsClientServerAddress -InterfaceIndex {index} -ServerAddresses {}",
                    servers.join(",")
                )
            };
            powershell(&script);
        }
        super::super::web::flush_dns();
        Ok(())
    }

    /// DHCP-provided servers, which Windows keeps even while static ones are set.
    pub fn network_servers() -> Vec<String> {
        let root = RegKey::predef(HKEY_LOCAL_MACHINE);
        let Ok(interfaces) = root.open_subkey_with_flags(INTERFACES, KEY_READ) else {
            return Vec::new();
        };
        interfaces
            .enum_keys()
            .flatten()
            .filter_map(|k| interfaces.open_subkey_with_flags(k, KEY_READ).ok())
            .filter_map(|k| k.get_value::<String, _>("DhcpNameServer").ok())
            .flat_map(|v| {
                v.split([' ', ','])
                    .filter(|s| !s.is_empty())
                    .map(String::from)
                    .collect::<Vec<_>>()
            })
            .collect()
    }
}

#[cfg(not(any(target_os = "macos", windows)))]
mod imp {
    use super::SavedDns;
    use anyhow::Result;

    pub fn point_to_resolver(_saved: Option<&SavedDns>) -> Result<Option<SavedDns>> {
        Ok(None)
    }

    pub fn restore(_saved: &SavedDns) -> Result<()> {
        Ok(())
    }

    pub fn network_servers() -> Vec<String> {
        Vec::new()
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn parses_and_filters_servers() {
        let list = parse_servers(
            ["192.168.1.1", "127.0.0.1", "nope", "1.1.1.1", "192.168.1.1"].into_iter(),
        );
        assert_eq!(
            list,
            vec![
                SocketAddr::from(([192, 168, 1, 1], 53)),
                SocketAddr::from(([1, 1, 1, 1], 53)),
            ]
        );
    }

    #[cfg(target_os = "macos")]
    #[test]
    fn reads_dhcp_servers() {
        let packet =
            "op = BOOTREPLY\ndomain_name_server (ip_mult): {192.168.0.1, 8.8.8.8}\nend (none):\n";
        assert_eq!(
            imp::parse_dhcp_packet(packet),
            vec!["192.168.0.1", "8.8.8.8"]
        );
    }
}
