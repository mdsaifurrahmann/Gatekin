mod commands;
mod elevate;
mod guard;
mod installs;
mod monitor;
mod paths;
mod resolver;
mod state;
mod storage;
mod sync;
mod update;
mod wdac;
mod web_dns;

use anyhow::Result;
use clap::{Args, Parser, Subcommand};
use std::path::PathBuf;
use std::sync::mpsc::Receiver;

#[derive(Parser, Debug)]
#[command(
    name = "gatekin",
    version,
    about = "Gatekin endpoint agent: application allowlisting managed by your IT team"
)]
pub struct Cli {
    #[command(subcommand)]
    pub command: Command,
    #[arg(long, global = true, env = "GATEKIN_DATA_DIR")]
    pub data_dir: Option<PathBuf>,
    #[arg(long, global = true, hide = true)]
    pub log_file: Option<PathBuf>,
    #[arg(long, global = true, hide = true)]
    pub service: bool,
}

#[derive(Subcommand, Debug)]
pub enum Command {
    #[command(about = "Enroll this computer with a Gatekin server")]
    Enroll {
        #[arg(long)]
        server: String,
        #[arg(long)]
        token: String,
    },
    #[command(about = "Install the agent and watchdog as system services (needs admin)")]
    Install {
        #[arg(long)]
        server: Option<String>,
        #[arg(long)]
        token: Option<String>,
    },
    #[command(about = "Run the agent in the foreground")]
    Run(RunArgs),
    #[command(about = "Keep the agent service running", hide = true)]
    Watchdog,
    #[command(about = "Show enrollment, mode and sync state")]
    Status,
    #[command(about = "Ask IT to approve a blocked file")]
    Request {
        path: PathBuf,
        #[arg(long)]
        reason: Option<String>,
    },
    #[command(
        about = "Emergency unlock without network: prints a challenge for IT, then takes their response"
    )]
    Unlock {
        #[arg(long, help = "The response code IT read back for the challenge")]
        code: Option<String>,
        #[arg(long, help = "End an active unlock now")]
        end: bool,
    },
    #[command(about = "Run an IT-approved admin tool with admin rights")]
    Elevate {
        path: PathBuf,
        #[arg(trailing_var_arg = true, allow_hyphen_values = true)]
        args: Vec<String>,
    },
    #[command(about = "Remove the agent using the uninstall code from the cockpit")]
    Uninstall {
        #[arg(long)]
        code: String,
    },
}

#[derive(Args, Debug, Clone)]
pub struct RunArgs {
    #[arg(long, help = "Only enforce on processes of the current user")]
    pub user_mode: bool,
    #[arg(long, help = "Only enforce on executables under this directory")]
    pub only_under: Option<PathBuf>,
    #[arg(long, help = "Do not show block dialogs")]
    pub no_prompt: bool,
    #[arg(long, hide = true)]
    pub guard: bool,
    #[arg(
        long,
        default_value_t = 100,
        help = "Process scan interval in milliseconds"
    )]
    pub scan_ms: u64,
}

fn init_logging(cli: &Cli) {
    use tracing_subscriber::EnvFilter;
    let filter = EnvFilter::try_from_default_env().unwrap_or_else(|_| EnvFilter::new("info"));
    let file = cli.log_file.as_ref().and_then(|path| {
        if std::fs::metadata(path).is_ok_and(|m| m.len() > 10 * 1024 * 1024) {
            let _ = std::fs::rename(path, path.with_extension("log.1"));
        }
        std::fs::OpenOptions::new()
            .create(true)
            .append(true)
            .open(path)
            .ok()
    });
    match file {
        Some(file) => tracing_subscriber::fmt()
            .with_env_filter(filter)
            .with_ansi(false)
            .with_writer(std::sync::Mutex::new(file))
            .init(),
        None => tracing_subscriber::fmt()
            .with_env_filter(filter)
            .with_writer(std::io::stderr)
            .init(),
    }
}

pub fn dispatch(cli: Cli, stop: Option<Receiver<()>>) -> Result<()> {
    let data_dir = cli.data_dir.clone().unwrap_or_else(paths::default_data_dir);
    match cli.command {
        Command::Enroll { server, token } => commands::enroll(&data_dir, &server, &token),
        Command::Install { server, token } => {
            commands::install(&data_dir, server.as_deref(), token.as_deref())
        }
        Command::Run(args) => commands::run(data_dir, args, stop),
        Command::Watchdog => commands::watchdog(&data_dir, stop),
        Command::Status => commands::status(&data_dir),
        Command::Request { path, reason } => commands::request(&data_dir, &path, reason.as_deref()),
        Command::Unlock { code, end } => commands::unlock(&data_dir, code.as_deref(), end),
        Command::Uninstall { code } => commands::uninstall(&data_dir, &code),
        Command::Elevate { path, args } => {
            let code = elevate::client(&path, &args)?;
            std::process::exit(code);
        }
    }
}

#[cfg(windows)]
fn service_body(stop: Receiver<()>) -> Result<()> {
    dispatch(Cli::parse(), Some(stop))
}

fn main() -> std::process::ExitCode {
    let cli = Cli::parse();
    init_logging(&cli);

    #[cfg(windows)]
    let result = if cli.service {
        let name = match cli.command {
            Command::Watchdog => paths::WATCHDOG_SERVICE,
            _ => paths::AGENT_SERVICE,
        };
        gatekin_platform::service::run_as_service(name, service_body)
    } else {
        dispatch(cli, None)
    };
    #[cfg(not(windows))]
    let result = dispatch(cli, None);

    match result {
        Ok(()) => std::process::ExitCode::SUCCESS,
        Err(e) => {
            eprintln!("gatekin: {e:#}");
            std::process::ExitCode::FAILURE
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use clap::CommandFactory;

    #[test]
    fn cli_definition_is_valid() {
        Cli::command().debug_assert();
    }

    #[test]
    fn parses_a_user_mode_run() -> Result<()> {
        let cli = Cli::try_parse_from([
            "gatekin",
            "run",
            "--user-mode",
            "--only-under",
            "/tmp/apps",
            "--no-prompt",
            "--data-dir",
            "/tmp/gk",
        ])?;
        let Command::Run(args) = cli.command else {
            anyhow::bail!("expected run")
        };
        assert!(args.user_mode && args.no_prompt);
        assert_eq!(args.only_under, Some(PathBuf::from("/tmp/apps")));
        assert_eq!(cli.data_dir, Some(PathBuf::from("/tmp/gk")));
        Ok(())
    }
}
