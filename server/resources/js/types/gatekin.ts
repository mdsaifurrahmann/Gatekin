export type Mode = 'learning' | 'monitor' | 'secure' | 'installation';
export type ComputerStatus = 'online' | 'offline' | 'tamper';
export type RequestStatus = 'pending' | 'approved' | 'rejected';
export type Scope = 'global' | 'group' | 'computer';
export type Duration = '1h' | '1d' | '7d' | 'always';

export type Computer = {
    id: number;
    uuid: string;
    hostname: string;
    os: 'macos' | 'windows';
    os_version: string | null;
    agent_version: string | null;
    group: { id: number; name: string };
    mode: Mode;
    mode_override: Mode | null;
    mode_until: string | null;
    status: ComputerStatus;
    logged_in_user: string | null;
    last_seen_at: string | null;
};

export type ApprovalRequest = {
    id: number;
    file_name: string;
    path: string;
    sha256: string;
    publisher: string | null;
    reason: string | null;
    username: string | null;
    status: RequestStatus;
    computer: {
        id: number;
        hostname: string;
        os: 'macos' | 'windows';
        group: string;
    };
    created_at: string;
    decided_at: string | null;
    decided_by: string | null;
    decision_scope: Scope | null;
    decision_duration: Duration | null;
    decision_note: string | null;
    reputation?: Reputation | null;
    catalog?: string[];
};

export type AgentEvent = {
    id: number;
    type: string;
    action: 'allowed' | 'blocked' | 'learned' | 'detected' | null;
    severity: 'info' | 'warning' | 'critical';
    occurred_at: string;
    username: string | null;
    path: string | null;
    sha256: string | null;
    publisher: string | null;
    computer: { id: number; hostname: string } | null;
};

export type Option = { id: number; name: string };

export type Paginated<T> = {
    data: T[];
    current_page: number;
    last_page: number;
    total: number;
    prev_page_url: string | null;
    next_page_url: string | null;
};

export type Reputation = {
    found: boolean;
    malicious: number;
    suspicious: number;
    engines: number;
    label: string | null;
    checked_at: string;
};
