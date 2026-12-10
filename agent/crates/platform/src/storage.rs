//! Removable storage: find connected USB and SD storage, and block it or make
//! it read-only.
//!
//! macOS polls DiskArbitration through `diskutil` and unmounts or remounts
//! volumes. Windows applies the Removable Storage Access group policy, which
//! the OS enforces for every removable disk.

use anyhow::Result;

#[derive(Debug, Clone, PartialEq, Eq)]
pub struct StorageVolume {
    pub disk: String,
    pub name: Option<String>,
    pub mount: Option<String>,
}

#[derive(Debug, Clone, PartialEq, Eq)]
pub struct StorageDevice {
    /// The OS handle for the whole device, such as `disk4` or a PnP id.
    pub disk: String,
    /// Stable identity used for the allowlist: the first volume's UUID on
    /// macOS, the PnP device instance id (which carries the serial) on Windows.
    pub id: String,
    pub name: String,
    pub bus: String,
    pub size: u64,
    pub volumes: Vec<StorageVolume>,
}

pub fn removable_devices() -> Vec<StorageDevice> {
    imp::removable_devices()
}

/// Unmount every volume and eject the device so it stays offline.
pub fn block_device(device: &StorageDevice) -> Result<()> {
    imp::block_device(device)
}

/// Remount every writable volume read-only.
pub fn make_read_only(device: &StorageDevice) -> Result<()> {
    imp::make_read_only(device)
}

/// True when any mounted volume still accepts writes.
pub fn has_writable_volume(device: &StorageDevice) -> bool {
    imp::has_writable_volume(device)
}

/// Apply a device-wide storage policy where the OS offers one (Windows).
/// `mode` is "allow", "read_only" or "block".
pub fn apply_storage_policy(mode: &str) -> Result<()> {
    imp::apply_storage_policy(mode)
}

/// Parse `diskutil list -plist external` output into devices, without the
/// per-disk details that need another call.
#[cfg(any(target_os = "macos", test))]
fn parse_diskutil_list(plist_xml: &[u8]) -> Vec<StorageDevice> {
    let Ok(plist::Value::Dictionary(root)) = plist::Value::from_reader_xml(plist_xml) else {
        return Vec::new();
    };
    let Some(disks) = root.get("AllDisksAndPartitions").and_then(|v| v.as_array()) else {
        return Vec::new();
    };
    let text = |d: &plist::Dictionary, key: &str| {
        d.get(key)
            .and_then(plist::Value::as_string)
            .filter(|s| !s.is_empty())
            .map(str::to_string)
    };
    disks
        .iter()
        .filter_map(plist::Value::as_dictionary)
        .filter_map(|disk| {
            let id = text(disk, "DeviceIdentifier")?;
            let mut volumes = Vec::new();
            let mut uuids = Vec::new();
            let children = ["Partitions", "APFSVolumes"]
                .iter()
                .filter_map(|k| disk.get(k).and_then(plist::Value::as_array))
                .flatten()
                .filter_map(plist::Value::as_dictionary);
            for part in std::iter::once(disk).chain(children) {
                if text(part, "VolumeName").is_none() && text(part, "MountPoint").is_none() {
                    continue;
                }
                if let Some(uuid) = text(part, "VolumeUUID") {
                    uuids.push(uuid);
                }
                volumes.push(StorageVolume {
                    disk: text(part, "DeviceIdentifier")?,
                    name: text(part, "VolumeName"),
                    mount: text(part, "MountPoint"),
                });
            }
            let name = volumes
                .iter()
                .find_map(|v| v.name.clone())
                .unwrap_or_else(|| "Untitled".into());
            Some(StorageDevice {
                id: uuids
                    .first()
                    .cloned()
                    .unwrap_or_else(|| format!("{id}:{name}")),
                disk: id,
                name,
                bus: String::new(),
                size: disk
                    .get("Size")
                    .and_then(plist::Value::as_unsigned_integer)
                    .unwrap_or(0),
                volumes,
            })
        })
        .collect()
}

#[cfg(target_os = "macos")]
mod imp {
    use super::{StorageDevice, parse_diskutil_list};
    use anyhow::{Result, bail};
    use std::process::Command;

    const DISKUTIL: &str = "/usr/sbin/diskutil";
    /// Buses that carry removable storage a person can plug in.
    const REMOVABLE_BUSES: [&str; 4] = ["USB", "Secure Digital", "Thunderbolt", "FireWire"];

    /// Debug builds can treat attached disk images whose volume name starts
    /// with `GATEKIN_STORAGE_TEST_IMAGES` as USB sticks, so the E2E run can
    /// exercise storage control without hardware or touching other images.
    fn test_image(device: &StorageDevice) -> bool {
        cfg!(debug_assertions)
            && std::env::var("GATEKIN_STORAGE_TEST_IMAGES")
                .is_ok_and(|prefix| !prefix.is_empty() && device.name.starts_with(&prefix))
    }

    fn info(disk: &str) -> Option<plist::Dictionary> {
        let out = Command::new(DISKUTIL)
            .args(["info", "-plist", disk])
            .output()
            .ok()?;
        plist::Value::from_reader_xml(out.stdout.as_slice())
            .ok()?
            .into_dictionary()
    }

    pub fn removable_devices() -> Vec<StorageDevice> {
        let Ok(out) = Command::new(DISKUTIL)
            .args(["list", "-plist", "external"])
            .output()
        else {
            return Vec::new();
        };
        parse_diskutil_list(&out.stdout)
            .into_iter()
            .filter_map(|mut device| {
                let details = info(&device.disk)?;
                let bus = details
                    .get("BusProtocol")
                    .and_then(plist::Value::as_string)
                    .unwrap_or_default()
                    .to_string();
                let wanted = REMOVABLE_BUSES.contains(&bus.as_str())
                    || (bus == "Disk Image" && test_image(&device));
                if !wanted {
                    return None;
                }
                if device.name == "Untitled" {
                    if let Some(media) = details
                        .get("MediaName")
                        .and_then(plist::Value::as_string)
                        .filter(|m| !m.is_empty())
                    {
                        device.name = media.to_string();
                    }
                }
                device.bus = bus;
                Some(device)
            })
            .collect()
    }

    fn run(args: &[&str]) -> Result<()> {
        let out = Command::new(DISKUTIL).args(args).output()?;
        if !out.status.success() {
            bail!(
                "diskutil {}: {}",
                args.join(" "),
                String::from_utf8_lossy(&out.stderr).trim()
            );
        }
        Ok(())
    }

    pub fn block_device(device: &StorageDevice) -> Result<()> {
        run(&["unmountDisk", "force", &device.disk])?;
        if device.bus != "Disk Image" {
            run(&["eject", &device.disk])?;
        }
        Ok(())
    }

    fn writable(disk: &str) -> bool {
        info(disk).is_some_and(|d| {
            d.get("MountPoint")
                .and_then(plist::Value::as_string)
                .is_some_and(|m| !m.is_empty())
                && d.get("WritableVolume").and_then(plist::Value::as_boolean) == Some(true)
        })
    }

    pub fn has_writable_volume(device: &StorageDevice) -> bool {
        device.volumes.iter().any(|v| writable(&v.disk))
    }

    pub fn make_read_only(device: &StorageDevice) -> Result<()> {
        for volume in device.volumes.iter().filter(|v| writable(&v.disk)) {
            run(&["unmount", "force", &volume.disk])?;
            run(&["mount", "readOnly", &volume.disk])?;
        }
        Ok(())
    }

    pub fn apply_storage_policy(_mode: &str) -> Result<()> {
        Ok(())
    }
}

#[cfg(windows)]
mod imp {
    use super::StorageDevice;
    use anyhow::Result;
    use std::process::Command;
    use winreg::RegKey;
    use winreg::enums::HKEY_LOCAL_MACHINE;

    /// Removable Storage Access policy, "Removable Disks" device class.
    const REMOVABLE_DISKS: &str = r"SOFTWARE\Policies\Microsoft\Windows\RemovableStorageDevices\{53f5630d-b6bf-11d0-94f2-00a0c91efb8b}";

    pub fn removable_devices() -> Vec<StorageDevice> {
        let script = "Get-CimInstance Win32_DiskDrive -Filter \"InterfaceType='USB'\" | \
                      Select-Object PNPDeviceID,Model,Size,DeviceID | ConvertTo-Json -Compress";
        let Ok(out) = Command::new("powershell")
            .args(["-NoProfile", "-NonInteractive", "-Command", script])
            .output()
        else {
            return Vec::new();
        };
        let Ok(value) = serde_json::from_slice::<serde_json::Value>(&out.stdout) else {
            return Vec::new();
        };
        let items = match value {
            serde_json::Value::Array(items) => items,
            other => vec![other],
        };
        items
            .iter()
            .filter_map(|d| {
                Some(StorageDevice {
                    disk: d.get("DeviceID")?.as_str()?.to_string(),
                    id: d.get("PNPDeviceID")?.as_str()?.to_string(),
                    name: d
                        .get("Model")
                        .and_then(|m| m.as_str())
                        .unwrap_or("USB drive")
                        .to_string(),
                    bus: "USB".into(),
                    size: d
                        .get("Size")
                        .and_then(serde_json::Value::as_u64)
                        .unwrap_or(0),
                    volumes: Vec::new(),
                })
            })
            .collect()
    }

    pub fn block_device(_device: &StorageDevice) -> Result<()> {
        Ok(())
    }

    pub fn make_read_only(_device: &StorageDevice) -> Result<()> {
        Ok(())
    }

    pub fn has_writable_volume(_device: &StorageDevice) -> bool {
        false
    }

    pub fn apply_storage_policy(mode: &str) -> Result<()> {
        let hklm = RegKey::predef(HKEY_LOCAL_MACHINE);
        if mode == "allow" {
            let _ = hklm.delete_subkey(REMOVABLE_DISKS);
            return Ok(());
        }
        let (key, _) = hklm.create_subkey(REMOVABLE_DISKS)?;
        key.set_value("Deny_Read", &u32::from(mode == "block"))?;
        key.set_value("Deny_Write", &1u32)?;
        key.set_value("Deny_Execute", &u32::from(mode == "block"))?;
        Ok(())
    }
}

#[cfg(not(any(target_os = "macos", windows)))]
mod imp {
    use super::StorageDevice;
    use anyhow::Result;

    pub fn removable_devices() -> Vec<StorageDevice> {
        Vec::new()
    }
    pub fn block_device(_device: &StorageDevice) -> Result<()> {
        Ok(())
    }
    pub fn make_read_only(_device: &StorageDevice) -> Result<()> {
        Ok(())
    }
    pub fn has_writable_volume(_device: &StorageDevice) -> bool {
        false
    }
    pub fn apply_storage_policy(_mode: &str) -> Result<()> {
        Ok(())
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    const LIST: &str = r#"<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0"><dict>
<key>AllDisksAndPartitions</key><array>
  <dict>
    <key>DeviceIdentifier</key><string>disk4</string>
    <key>Size</key><integer>8388608</integer>
    <key>Partitions</key><array>
      <dict>
        <key>DeviceIdentifier</key><string>disk4s1</string>
        <key>MountPoint</key><string>/Volumes/GKTEST</string>
        <key>VolumeName</key><string>GKTEST</string>
        <key>VolumeUUID</key><string>2CAB9175-D7CD-321A-B2C1-96806CBC8D9D</string>
      </dict>
      <dict><key>DeviceIdentifier</key><string>disk4s2</string><key>Content</key><string>EFI</string></dict>
    </array>
  </dict>
  <dict>
    <key>DeviceIdentifier</key><string>disk5</string>
    <key>Size</key><integer>1000</integer>
    <key>VolumeName</key><string>CAMERA</string>
    <key>MountPoint</key><string>/Volumes/CAMERA</string>
  </dict>
</array></dict></plist>"#;

    #[test]
    fn parses_partitioned_and_bare_disks() {
        let devices = parse_diskutil_list(LIST.as_bytes());

        assert_eq!(devices.len(), 2);
        assert_eq!(devices[0].disk, "disk4");
        assert_eq!(devices[0].id, "2CAB9175-D7CD-321A-B2C1-96806CBC8D9D");
        assert_eq!(devices[0].name, "GKTEST");
        assert_eq!(devices[0].volumes.len(), 1);
        assert_eq!(devices[0].volumes[0].disk, "disk4s1");
        assert_eq!(devices[1].id, "disk5:CAMERA");
        assert_eq!(
            devices[1].volumes[0].mount.as_deref(),
            Some("/Volumes/CAMERA")
        );
    }

    #[test]
    fn ignores_garbage() {
        assert!(parse_diskutil_list(b"not a plist").is_empty());
    }
}
