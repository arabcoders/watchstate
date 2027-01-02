export interface GuideEntry {
  title: string;
  description?: string;
  url: string;
  icon: string;
}

export interface UserStatisticsCounts {
  total: number;
  watched: number;
  in_progress: number;
}

export interface UserStatisticsShow extends UserStatisticsCounts {
  title: string;
  year: number | null;
  status: 'not_started' | 'in_progress' | 'fully_watched';
  last_played_at: number | null;
  history_id: number;
}

export type UserStatisticsShowFilter = 'all' | UserStatisticsShow['status'];

export interface UserStatisticsItem {
  title: string;
  type: 'movie' | 'episode';
  year: number | null;
  season: number | null;
  episode: number | null;
  history_id: number;
}

export interface UserStatisticsProgressItem extends UserStatisticsItem {
  progress: number;
}

export interface RecentHistoryCard extends UserStatisticsItem {
  timestamp: number | null;
  timestampTooltip: string;
  progress?: number;
  watched?: boolean;
}

export interface StatisticsPosterProps {
  historyId?: number;
  image?: string | null;
  title: string;
  user: string;
  preview?: boolean;
}

export interface BackendItemLinkProps {
  backend: string;
  color: 'neutral' | 'warning' | 'error';
  icon?: string;
  url?: string | null;
  wide?: boolean;
}

export interface HistoryRecordLinkProps {
  stateId: number;
  currentStateId: number;
  user: string;
}

export interface RecentHistoryCardsProps {
  items: Array<RecentHistoryCard>;
  user: string;
  posterEnable: boolean;
  timestampLabel?: string;
  showState?: boolean;
  attribution?: Record<number, string>;
  maskable?: boolean;
}

export interface UserStatisticsActivityDay {
  date: string;
  movies: number;
  episodes: number;
}

export type WatchActivityPeriod = 'week' | 'month' | 'quarter' | 'year';

export interface UserStatisticsReport {
  version: number;
  generated_at: number;
  completed_at: number;
  summary: {
    movies: UserStatisticsCounts;
    episodes: UserStatisticsCounts;
    shows: {
      total: number;
      started: number;
      in_progress: number;
      fully_watched: number;
    };
  };
  genres: Array<{ name: string; movies: number; shows: number; total: number }>;
  shows: Array<UserStatisticsShow>;
  in_progress: {
    movies: Array<UserStatisticsProgressItem>;
    episodes: Array<UserStatisticsProgressItem>;
  };
  recent: Array<UserStatisticsItem & { played_at: number }>;
  insights?: {
    activity: Array<UserStatisticsActivityDay>;
    top_shows: Array<Pick<UserStatisticsShow, 'title' | 'total' | 'watched' | 'history_id'>>;
    movie_decades: Array<{ decade: number | null; movies: number }>;
  };
}

export interface UserStatisticsResponse {
  report: UserStatisticsReport | null;
  queued: boolean;
  queued_event: string | null;
  stale: boolean;
}

export interface UserStatisticsRunResponse {
  queued: boolean;
  running: boolean;
  event_id: string;
  message: string;
}

/**
 * Common error structure for API responses.
 */
export interface GenericError {
  error: {
    /** The error code. usually http status code */
    code: number;
    /** The error message */
    message: string;
  };
}

/**
 * Common response structure for API responses.
 */
export interface GenericResponse {
  info: {
    /** The response code. usually http status code */
    code: number;
    /** The response message */
    message: string;
  };
}

export interface RelatedHistoryEvent {
  id: string;
  name: string;
  status: number;
  status_name: string;
  timestamp: string;
}

export interface RelatedHistoryLog {
  filename: string;
  entry: ServerJsonLogEntry;
}

export interface RelatedHistoryResponse {
  logs: Array<RelatedHistoryLog>;
  events: Array<RelatedHistoryEvent>;
}

export interface FetchEventSourceInit {
  headers: Record<string, string>;
  signal: AbortSignal;
  onopen?: (response: Response) => Promise<void>;
  onmessage: (message: { id: string; event: string; data: string }) => void | Promise<void>;
  onclose: () => void;
  onerror?: (error: unknown) => number | undefined;
}

export interface ConsoleSessionItem {
  token: string;
  command: string;
  status: 'queued' | 'running' | 'completed';
  cwd: string | null;
  created_at: string | null;
  updated_at: string | null;
  started_at: string | null;
  finished_at: string | null;
  expires_at: string | null;
  available_until: string | null;
  exit_code: number | null;
  outcome:
    | 'success'
    | 'command_failure'
    | 'timed_out'
    | 'cancelled'
    | 'worker_lost'
    | 'process_start_failed'
    | 'storage_failure'
    | null;
  failure_reason: string | null;
  last_sequence: number;
  connections: number;
}

export interface AuthUserResponse {
  username: string;
  created_at: string;
  expires_at: string;
  refresh_required: boolean;
}

export interface AuthRefreshResponse {
  token: string;
  username: string;
  created_at: string;
  expires_at: string;
  refreshed: boolean;
}

export interface AuthHasUserResponse {
  token?: string;
  auto_login?: boolean;
  oidc_available?: boolean;
}

export interface AuthTokenResponse {
  token?: string;
}

export type JsonPrimitive = string | number | boolean | null;

export type JsonValue = JsonPrimitive | Array<JsonValue> | JsonObject;

export interface JsonObject {
  [key: string]: JsonValue;
}

export type EnvConfigValue =
  | string
  | number
  | boolean
  | null
  | Array<string>
  | Array<number>
  | Array<boolean>
  | Record<string, string | number | boolean | null>;

/**
 * Identity list item from /api/identities endpoint.
 */
export interface IdentityListItem {
  /** Identity name */
  identity: string;
  /** List of backend names for this identity */
  backends: Array<string>;
}

/**
 * Make pagination
 */
export interface PaginationItem {
  page: number;
  text: string;
  selected: boolean;
}

/**
 * Generic pagination structure used across multiple API endpoints.
 */
export interface PaginationInfo {
  /** Current page number */
  current_page: number;
  /** Items per page */
  perpage: number;
  /** Total number of items */
  total: number;
  /** Total number of pages */
  last_page?: number;
  /** Previous page URL */
  prev_url?: string | null;
  /** Next page URL */
  next_url?: string | null;
  /** First page URL */
  first_url?: string;
  /** Last page URL */
  last_url?: string;
}

/**
 * Generic API response wrapper with pagination.
 */
export interface PaginatedResponse<T> {
  /** Array of items */
  items: Array<T>;
  /** Pagination information */
  paging: PaginationInfo;
}

/**
 * Generic searchable field definition used in multiple endpoints.
 */
export interface SearchableField {
  /** Unique field identifier */
  field: string;
  /** Human-readable field name */
  name: string;
  /** Field description */
  description: string;
  /** Field data type */
  type: 'text' | 'number' | 'boolean' | 'date' | 'json';
}

/**
 * Generic command structure used for utility commands.
 */
export interface UtilityCommand {
  /** Command ID number for display */
  id: number;
  /** Human-readable command title */
  title: string;
  /** Command template with placeholders */
  command: string;
  /** Optional state key to check if command is available */
  state_key?: string;
}

/**
 * Request options for the request utility function.
 * Extends the native RequestInit but allows specifying headers as a plain object.
 */
export interface RequestOptions extends Omit<RequestInit, 'headers'> {
  /** skip the `/v1/api` prefix */
  no_prefix?: boolean;
  headers?: Record<string, string>;
}

export type PlayerSubtitleRenderer = 'native' | 'assjs';

export type PlayerSubtitleDeliveryFormat = 'vtt' | 'ass';

export type PlayerSubtitleDeliveryMode = 'burned' | 'soft';

export interface WatchStatePageHeaderProps {
  icon?: string;
  sectionLabel?: string;
  pageLabel?: string;
  description?: string;
  contentClass?: string;
  headingClass?: string;
}

export interface PlayerSubtitleTrack {
  id: string;
  source: string;
  kind: 'internal' | 'external';
  label: string;
  name: string;
  lang: string;
  renderer: PlayerSubtitleRenderer;
  delivery_format: PlayerSubtitleDeliveryFormat;
  url: string;
  isText: boolean;
  isBitmap: boolean;
}

/**
 * Version response structure from /api/version endpoint.
 */
export interface VersionResponse {
  /** The version information */
  version: string;
  /** The git sha */
  sha: string;
  /** The build date */
  build: string;
  /** The git branch */
  branch: string;
  /** Whether running in a container */
  container: boolean;
}

/**
 * Log file item structure from /api/logs endpoint.
 */
export interface LogItem {
  /** The log file name */
  filename: string;
  /** The log type (e.g., 'app', 'task', 'access') */
  type: string;
  /** The log date in YYYYMMDD format */
  date: string;
  /** The file size in bytes */
  size: number;
  /** The last modified timestamp */
  modified: string;
}

/**
 * Individual log entry structure from log file content.
 */
export interface LogEntry {
  /** Unique identifier for the log entry */
  id: string;
  /** Associated item ID if available */
  item_id: string | null;
  /** Associated event ID if available */
  event_id: string | null;
  /** User associated with the log entry */
  user: string | null;
  /** Backend associated with the log entry */
  backend: string | null;
  /** Timestamp of the log entry */
  date: string | null;
  /** Parsed log level if available */
  level: string | null;
  /** The log message text */
  text: string;
}

/**
 * Log file content response from /api/log/[filename] endpoint.
 */
export interface LogResponse {
  /** The log file name */
  filename: string;
  /** Current offset position */
  offset: number;
  /** Next offset for pagination, null if no more data */
  next: number | null;
  /** Maximum number of lines in the file */
  max: number;
  /** Array of log entries */
  lines: Array<ServerJsonLogEntry>;
  /** Parser type */
  parser?: string | null;
}

export interface ServerJsonLogSource {
  path?: string;
  file?: string;
  module?: string;
  function?: string;
  line?: number | string;
}

export interface ServerJsonLogProcess {
  id?: number | string;
  name?: string;
}

export interface ServerJsonLogStackFrame {
  file?: string;
  line?: number | string;
  function?: string;
  class?: string;
  type?: string;
  [key: string]: unknown;
}

export interface ServerJsonLogException {
  type?: string;
  code?: number | string | boolean;
  message?: string;
  file?: string;
  line?: number | string;
  trace?: Array<ServerJsonLogStackFrame> | null;
  [key: string]: unknown;
}

export interface ServerJsonLogEntry {
  id: string;
  message: string;
  datetime: string;
  level: string;
  levelno?: number;
  logger: string;
  source?: ServerJsonLogSource;
  process?: ServerJsonLogProcess;
  fields?: Record<string, unknown>;
  exception?: ServerJsonLogException | null;
}

/**
 * Backend options interface based on servers.spec.php
 * All properties are optional and strictly typed - no dynamic properties allowed
 */
export interface BackendOptions {
  /** List of library IDs to ignore when syncing */
  ignore?: string;
  /** How many items to get per request when syncing (min 300) */
  LIBRARY_SEGMENT?: number;
  /** Plex admin token to use to manage limited users */
  ADMIN_TOKEN?: string;
  /** Whether to dump the webhook payload into json file */
  DUMP_PAYLOAD?: boolean;
  /** Whether to enable debug tracing when operations are running */
  DEBUG_TRACE?: boolean;
  /** Enable dry-run changes will not be committed in supported context */
  DRY_RUN?: boolean;
  /** The max range a single record/episode can cover (default is 5) */
  MAX_EPISODE_RANGE?: number;
  /** HTTP client timeout configuration */
  client?: {
    /** The http timeout per request to the backend */
    timeout?: number;
    /** The http version to use when making requests to the backend */
    http_version?: number;
    /** Whether to verify the backend host SSL certificate */
    verify_host?: boolean;
  };
  /** Whether the token has limited access */
  is_limited_token?: boolean;
  /** Plex user PIN */
  PLEX_USER_PIN?: number;
  /** Mark the plex user as home user */
  plex_external_user?: boolean;
  /** Mark the plex user as invited guest */
  plex_guest_user?: boolean;
  /** Plex admin user PIN */
  ADMIN_PLEX_USER_PIN?: number;
  /** Plex.tv user UUID */
  plex_user_uuid?: string;
  /** The original backend name of which this backend created from */
  ALT_NAME?: string;
  /** The original user ID of which this user is sub user of */
  ALT_ID?: number;
  /** The plex username */
  plex_user_name?: string;
  /** Prevent backend from marking items as unplayed */
  DISABLE_MARK_UNPLAYED?: boolean;
}

/**
 * Represents a single backend item response.
 */
export interface Backend {
  /** Backend name (unique, lower case, a-z, 0-9, _) */
  name: string;
  /** Backend type (e.g., 'plex', 'jellyfin', etc.) */
  type: string;
  /** Backend URL (maybe empty for some types) */
  url: string;
  /** API key or token */
  token: string;
  /** Backend UUID/identifier */
  uuid: string;
  /** User ID associated with this backend */
  user: string;
  /** Import options */
  import: {
    /** Whether import is enabled */
    enabled: boolean;
    /** Last successful import timestamp (ISO string) */
    lastSync?: string;
  };
  /** Export options */
  export: {
    /** Whether export is enabled */
    enabled: boolean;
    /** Last successful export timestamp (ISO string) */
    lastSync?: string;
  };
  /** Backend URLs for webhooks and other operations */
  urls?: {
    /** Webhook URL for this backend */
    webhook: string;
  };
  /** Additional backend options with proper typing */
  options: BackendOptions;
}

/**
 * Represents a backend member option for backend user selection.
 */
export interface BackendUser {
  /** User ID */
  id: string;
  /** User name */
  name: string;
  /** Optional token error */
  token_error?: string;
  /** Optional token */
  token?: string;
  /** Optional user type */
  type?: string;
  /** Optional user uuid */
  uuid?: string;
}

/**
 * Extended backend user interface for edit pages with additional Plex properties.
 */
export interface BackendEditUser extends BackendUser {
  /** Whether the user is a guest (for Plex) */
  guest?: boolean;
  /** User UUID (for Plex) */
  uuid?: string;
}

/**
 * Represents a server for the server dropdown.
 */
export interface BackendServer {
  /** Server UUID */
  uuid: string;
  /** Server URI */
  uri: string;
  /** Server name */
  name: string;
  /** Server identifier */
  identifier: string;
}

/**
 * Environment variable definition.
 */
export interface EnvVar {
  /** Environment variable key (e.g., 'WS_CRON_IMPORT') */
  key: string;
  /** Current value of the variable */
  value?: string | number | boolean;
  /** Description of what this variable does */
  description: string;
  /** Data type expected for this variable */
  type: 'string' | 'int' | 'bool';
  /** Whether the value should be masked in the UI */
  mask: boolean;
  /** Whether this variable is considered dangerous to modify */
  danger?: boolean;
  /** Whether this variable is deprecated */
  deprecated?: boolean;
  /** If this option is present, a select option should be shown */
  choices?: Array<string> | null;
  /** The linked config variable */
  config?: string;
  /** The linked config value */
  config_value?: EnvConfigValue;
}

/**
 * Represents an event object from the API.
 */
export interface EventsItem {
  /** Event ID */
  id: string;
  /** Event name/type */
  event: string;
  /** Event reference (optional) */
  reference?: string;
  /** Event status code (0=pending, 1=running, 2=successful, 3=failed, 4=cancelled) */
  status: number;
  /** Human-readable status name */
  status_name: string;
  /** Creation timestamp */
  created_at: string;
  /** Last update timestamp (optional) */
  updated_at?: string;
  /** Event data payload (optional) */
  event_data?: JsonObject;
  /** Event logs array (optional) */
  logs?: Array<LogEntry | ServerJsonLogEntry>;
  /** Event options (optional) */
  options?: JsonObject;
  /** Display toggle for event data (UI state) */
  _display?: boolean;
  /** Delay in seconds (optional) */
  delay_by?: number;
}

/**
 * Represents an item currently held by the transport queue.
 */
export interface TransportQueueItem {
  id: string;
  event: string;
  state: 'pending' | 'processing' | 'failed';
  created_at: string;
}

export interface TransportQueueDetail extends TransportQueueItem {
  data: JsonObject;
  options: JsonObject;
}

/**
 * Event statistics from /api/system/events/stats endpoint.
 */
export interface EventsStats {
  /** Number of queued (pending) events */
  pending: number;
  /** Number of currently running events */
  running: number;
  /** Number of successfully completed events */
  completed: number;
  /** Number of failed events */
  failed: number;
  /** Number of cancelled events */
  cancelled: number;
}

export interface SystemStats {
  events: PendingStats;
  transport: PendingStats;
}

export interface SystemProcess {
  user: string;
  pid: string;
  cpu: string;
  mem: string;
  vsz: string;
  rss: string;
  tty: string;
  stat: string;
  start: string;
  time: string;
  command: string;
}

export interface URLCheckHeader {
  key: string;
  value: string;
  sensitive?: boolean;
}

export interface URLCheckRequest {
  url: string;
  method: string;
  headers: Array<URLCheckHeader>;
}

export interface URLCheckResponse {
  request: {
    url: string;
    method: string;
    headers: Record<string, string>;
  };
  response: {
    status: number | null;
    headers: Record<string, string>;
    body: string;
  };
}

export interface HeaderStatusProps {
  stats: SystemStats;
  loading: boolean;
  error?: string;
}

export interface PendingStats {
  pending: number;
}

export interface IndexLogFile {
  type: string;
  filename: string;
  date: number;
  size: number;
  modified: string;
  lines: Array<LogEntry | ServerJsonLogEntry>;
}

export interface SchedulerStatus {
  status: boolean;
  message: string;
  restartable: boolean;
}

/**
 *  Represents a scheduled task item from the API.
 */
export interface TaskItem {
  /** Unique task name (used as key) */
  name: string;
  /** Task description */
  description?: string;
  /** Cron timer string */
  timer: string;
  /** Command to run */
  command: string;
  /** Arguments for the command */
  args?: string;
  /** Whether the task is enabled */
  enabled: boolean;
  /** Whether the task can be disabled */
  allow_disable: boolean;
  /** Last actual task run time (ISO string or null) */
  prev_run: string | null;
  /** Event id for the last actual task run */
  prev_run_event_id?: string | null;
  /** Next run time (ISO string or null) */
  next_run: string | null;
  /** Whether the task is currently queued */
  queued?: boolean;
}

/**
 * Represents a prune handler from the API.
 */
export interface PrunerItem {
  /** Normalized pruner name */
  name: string;
  /** Display name (human-readable) */
  display_name: string;
  /** Description of what the pruner does */
  description?: string;
  /** Cron expression */
  cron: string | null;
  /** Whether the pruner is enabled */
  enabled: boolean;
  /** Next scheduled run (ISO string or null) */
  next_run: string | null;
}

/**
 * Represents a backup file with metadata and download/restore functionality.
 */
export interface BackupItem {
  /** Original filename of the backup */
  filename: string;
  /** File size in bytes */
  size: number;
  /** Creation/modification date as ISO string */
  date: string;
  /** Type of backup (e.g., 'automatic', 'manual') */
  type: string;
}

export interface BackupRestoreTargetItem {
  label: string;
  value?: string;
  type?: 'label' | 'item';
}

/**
 * Represents the backends available for a specific identity.
 */
export interface IdentityBackends {
  /** Identity name */
  identity: string;
  /** Array of backend names available for this identity */
  backends: Array<string>;
}

/**
 * Base media item interface with common properties shared across different item types.
 */
export interface BaseMediaItem {
  /** Unique record ID */
  id: string | number;
  /** Type of item (e.g., 'movie', 'episode', 'show') */
  type: string;
  /** Title of the content */
  title: string;
  /** Optional subtitle/content title */
  content_title?: string;
  /** Path to the content file (maybe missing) */
  content_path?: string;
  /** Whether the item has been watched */
  watched: boolean;
  /** Unix timestamp when last updated */
  updated_at: number;
}

/**
 * Extended media item with backend reporting information.
 */
export interface MediaItemWithBackends extends BaseMediaItem {
  /** Backends that reported this item */
  reported_by: Array<string>;
  /** Backends that did NOT report this item */
  not_reported_by: Array<string>;
}

export interface GuidProvider {
  /** Provider name (e.g., 'tvdb', 'imdb') */
  guid: string;
  validator: {
    /** Regex pattern string */
    pattern: string;
    /** Example value */
    example: string;
  };
}

export interface IgnoreItem {
  /** Unique rule identifier */
  rule: string;
  /** Backend name */
  backend: string;
  /** GUID provider */
  db: string;
  /** GUID value */
  id: string;
  /** Type of item (show, movie, episode) */
  type: string;
  /** If true, rule is scoped */
  scoped: boolean;
  /** Source backend item ID for a scoped rule */
  scoped_to?: string | number | null;
  /** Optional title for the rule */
  title?: string | null;
  /** Creation date (ISO string) */
  created: string;
}

export type MediaHealthStatus =
  | 'healthy'
  | 'file_missing'
  | 'partial'
  | 'duplicate_reference'
  | 'guid_conflict'
  | 'duplicate_guid'
  | 'metadata_disagreement'
  | 'path_disagreement'
  | 'weak_match';

export interface MediaHealthSummary {
  total: number;
  actionable_count: number;
  statuses: Record<string, number>;
  generated_at?: number;
  completed_at?: number;
  duration_seconds?: number;
  memory_current_bytes?: number;
  memory_peak_bytes?: number;
  memory_peak_mb?: number;
}

export interface MediaHealthReport {
  id: number;
  status: string;
  generated_at: number;
  completed_at: number | null;
  version: number;
  state_count: number;
  backend_count: number;
  summary: MediaHealthSummary;
  error?: string | null;
}

export interface MediaHealthSignals {
  backends?: Array<string>;
  backend_items?: Record<
    string,
    {
      id?: string;
      type?: string;
      title?: string;
      year?: number | null;
      season?: number | null;
      episode?: number | null;
      path?: string;
      webUrl?: string | null;
    }
  >;
  missing_backends?: Array<string>;
  paths?: Record<string, string>;
  path_suffixes?: Record<string, string>;
  file_checks?: Record<
    string,
    {
      backend: string;
      path: string;
      status: boolean;
      message: string;
    }
  >;
  missing_files?: Array<{
    backend: string;
    path: string;
    status: boolean;
    message: string;
  }>;
  guids?: Record<string, string | number>;
  guid_conflicts?: Record<string, Record<string, Array<string>>>;
  metadata_conflicts?: Record<string, Record<string, Array<string>>>;
  duplicate_guid?: {
    key: string;
    value: string | number;
    state_ids: Array<number>;
  };
  duplicate_reference?: {
    path: string;
    state_ids: Array<number>;
  };
}

export interface MediaHealthItem {
  id: number;
  report_id: number;
  state_id: number;
  type: string;
  title: string;
  year?: number | null;
  season?: number | null;
  episode?: number | null;
  status: MediaHealthStatus;
  severity: number;
  confidence: number;
  backend_count: number;
  expected_backend_count: number;
  reasons: Array<string>;
  signals: MediaHealthSignals;
}

export type MediaHealthItemWithUI = MediaHealthItem & {
  expand_duplicate_path?: boolean;
  expand_file_checks?: boolean;
  expand_paths?: boolean;
  show_details?: boolean;
};

export interface MediaHealthResponse {
  report: MediaHealthReport | null;
  queued: boolean;
  queued_event?: string | null;
  stale: boolean;
}

export interface MediaHealthRunResponse {
  queued: boolean;
  running: boolean;
  event_id?: string | null;
  message: string;
}

export interface BackendReportCounts {
  total: number;
  watched: number;
  unwatched: number;
  in_progress: number;
}

export type BackendReportTypeSummary = BackendReportCounts;

export interface BackendReportLibrarySummary extends BackendReportCounts {
  id: string;
  title?: string;
  type: 'movie' | 'show' | 'mixed';
}

export interface BackendReportBackendSummary extends BackendReportCounts {
  configured: boolean;
  types: Record<'movie' | 'episode', BackendReportTypeSummary>;
  libraries: Array<BackendReportLibrarySummary>;
}

export interface BackendReportOriginSummary extends BackendReportCounts {
  types: Record<'movie' | 'episode', BackendReportTypeSummary>;
}

export interface BackendReportIdentitySummary extends BackendReportCounts {
  duration_seconds: number;
  types: Record<'movie' | 'episode', BackendReportTypeSummary>;
  backends: Record<string, BackendReportBackendSummary>;
  origins: Record<string, BackendReportOriginSummary>;
}

export interface BackendReport {
  id: number;
  status: string;
  generated_at: number;
  completed_at: number | null;
  version: number;
  backend_count: number;
  identity: string;
  summary: BackendReportIdentitySummary | null;
  error: string | null;
}

export interface BackendReportResponse {
  report: BackendReport | null;
  queued: boolean;
  queued_event?: string | null;
}

export interface BackendReportRunResponse {
  queued: boolean;
  running: boolean;
  event_id?: string | null;
  message: string;
}

/**
 * /changelog API response item.
 */
export interface ChangeSet {
  /** The git tag for this changeset */
  tag: string;
  /** full tag SHA */
  full_sha: string;
  /** Date of the tag */
  date: string;
  /** Changelog messages */
  commits: Array<{
    /** Short commit SHA */
    sha: string;
    /** Full commit SHA */
    full_sha: string;
    /** Commit message */
    message: string;
    /** Commit author */
    author: string;
    /** Commit date */
    date: string;
  }>;
  /** Merge commits and their insertion positions in the commit list. */
  merges?: Array<ChangeSet['commits'][number] & { position: number }>;
}

/**
 * /system/suppressor API response item.
 */
export interface SuppressionItem {
  id: string | null;
  rule: string;
  example: string;
  type: 'contains' | 'regex';
}

export interface SuppressionResponse {
  items: Array<SuppressionItem>;
  types: Array<SuppressionItem['type']>;
}

/**
 * Represents a backend member in the identity provisioning UI.
 */
export interface IdentityProvisionMember {
  /** Unique identifier for the user */
  id: string;
  /** Backend name this user belongs to */
  backend: string;
  /** Normalized username */
  username: string;
  /** Real/display name of the user */
  real_name: string;
  /** Whether this user requires PIN authentication */
  protected?: boolean;
  /** User-specific options (mainly for Plex PIN) */
  options?: {
    /** Plex user PIN (4 digits) */
    PLEX_USER_PIN?: string;
    [key: string]: JsonValue;
  };
}

/**
 * FFProbe stream information.
 */
export interface FFProbeStream {
  /** Stream index in the file */
  index: number;
  /** Type of stream (video, audio, subtitle) */
  codec_type: 'video' | 'audio' | 'subtitle';
  /** Codec name (e.g., 'h264', 'aac', 'subrip') */
  codec_name: string;
  /** Stream tags containing metadata */
  tags?: {
    /** Stream title */
    title?: string;
    /** Language code */
    language?: string;
    [key: string]: JsonValue;
  };
  /** Stream disposition flags */
  disposition?: {
    /** Whether this is the default stream */
    default?: number;
    [key: string]: JsonValue;
  };

  [key: string]: JsonValue;
}

/**
 * Media file information with ffprobe data and subtitles.
 */
export interface MediaFile {
  /** Full path to the media file */
  path: string;
  /** Array of backend names that have this file */
  source: Array<string>;
  /** FFProbe data for the file */
  ffprobe: {
    /** Array of streams in the media file */
    streams: Array<FFProbeStream>;
    /** Format information */
    format: {
      /** Duration in seconds */
      duration?: string;
      /** Size in bytes */
      size?: string;
      /** Bitrate */
      bit_rate?: string;
      [key: string]: JsonValue;
    };
  };
  /** Array of external subtitle file paths */
  subtitles: Array<string>;
}

/**
 * History item that can be played.
 */
export interface PlayableItem {
  /** Item ID */
  id: string | number;
  /** Item type (movie, episode) */
  type: string;
  /** Item title */
  title: string;
  /** Content title (episode title, etc.) */
  content_title?: string;
  /** Whether the item has been watched */
  watched: boolean;
  /** Array of available media files */
  files?: Array<MediaFile>;
  /** Hardware capabilities */
  hardware?: {
    /** Available codecs */
    codecs: Array<{
      /** Codec identifier (e.g., 'libx264', 'h264_vaapi') */
      codec: string;
      /** Human-readable codec name */
      name: string;
      /** Whether this codec uses hardware acceleration */
      hwaccel: boolean;
    }>;
    /** Available VAAPI devices */
    devices?: Array<string>;
  };
}

/**
 * Search item structure from /api/backend/{backend}/search endpoint.
 */
export interface SearchItem {
  poster?: string | null;
  /** Unique item ID */
  id: string | number;
  /** Item type ('movie', 'episode', 'show') */
  type: 'movie' | 'episode' | 'show';
  /** Item title */
  title: string;
  /** Optional content title (episode title, etc.) */
  content_title?: string;
  /** Path to the content file */
  content_path?: string;
  /** Whether the item has been watched */
  watched: boolean;
  /** Unix timestamp when last updated */
  updated_at?: number;
  /** Alternative timestamp field */
  updated?: number;
  /** Backend that provided this item */
  via: string;
  /** Web URL to view this item in the backend */
  webUrl?: string;
  /** Release year */
  year?: number;
  /** Additional metadata from backend */
  metadata?: JsonObject;
}

/**
 * History item structure from /api/history endpoint.
 */
export interface HistoryItem {
  /** Unique history item ID */
  id: number;
  /** Item type (movie, episode) */
  type: string;
  /** Last updated timestamp */
  updated: number;
  /** Whether the item has been watched */
  watched: boolean;
  /** Backend that reported this item */
  via: string;
  /** Item title */
  title: string;
  /** Release year */
  year?: number;
  /** Season number (for episodes) */
  season?: number;
  /** Episode number (for episodes) */
  episode?: number;
  /** Parent/show title (for episodes) */
  parent?: string;
  /** Global unique identifiers */
  guids: Record<string, string>;
  /** Metadata from different backends */
  metadata: {
    [backend: string]: {
      id: string;
      type: 'episode' | 'movie' | 'show';
      watched: '1' | '0';
      via: string;
      title: string;
      guids: Record<string, string>;
      added_at: number;
      extra: {
        genres: Array<string>;
        title: string;
        date: string;
        favorite: number;
        overview: string;
      };
      library: '22717';
      show: '259409';
      season: '4';
      episode: '10';
      parent: Record<string, string>;
      year: number;
      multi: boolean;
      path: string;
      played_at: number;
      progress: number;
      webUrl: string;
    };
  };
  /** Additional data */
  extra: JsonObject;
  /** Created timestamp */
  created_at: number;
  /** Updated timestamp */
  updated_at: number;
  /** Full title computed by frontend */
  full_title?: string;
  /** Content title (episode title, etc.) */
  content_title?: string;
  /** Content overview/description */
  content_overview?: string;
  /** Content genres */
  content_genres?: Array<string>;
  /** Content path */
  content_path?: string;
  /** Whether content file exists on disk */
  content_exists?: boolean;
  /** Relative GUIDs for episodes */
  rguids?: Record<string, string>;
  /** Backends that reported this item */
  reported_by: Array<string>;
  /** Backends that did NOT report this item */
  not_reported_by: Array<string>;
  /** Web URL for this item */
  webUrl?: string;
  /** Whether this item has tainted data */
  isTainted?: boolean;
  /** Event type/name associated with this history item */
  event?: string;
  /** Progress information (in seconds or other format) */
  progress?: number | string;
  /** Available media files */
  files?: Array<MediaFile>;
  /** IDs of records referencing the same content path */
  duplicate_reference_ids?: Array<number>;
}

export type HistoryListItem = Omit<
  HistoryItem,
  'metadata' | 'extra' | 'files' | 'parent' | 'rguids'
> & {
  metadata?: Record<string, { via?: string }>;
  extra?: Record<string, unknown>;
  files?: Array<unknown>;
  parent?: Record<string, string>;
  rguids?: Record<string, string>;
  full_title?: string;
  showRawData?: boolean;
  expand_title?: boolean;
  expand_path?: boolean;
};

export interface HistoryViewProps {
  items: Array<HistoryListItem>;
  selectedIds: Array<number>;
  posterEnable: boolean;
  user: string;
}

export interface HistorySearchableField {
  key: string;
  display?: string;
  description?: string;
  type?: string | Array<string>;
}

export interface HistorySearchFilter {
  id: number;
  field: string;
  value: string;
}

export type HistoryFilterQuery = Record<string, string | Array<string>>;
export type HistoryExportFilters = Record<string, string | number | Array<string>>;

export interface HistoryFilterOptions {
  genres: Array<string>;
  libraries: Array<{ value: string; label: string }>;
}

export interface HistoryFiltersProps {
  query: HistoryFilterQuery;
  searchable: Array<HistorySearchableField>;
  options: HistoryFilterOptions;
  loading: boolean;
}

export interface HistoryExportChoice {
  scope: 'matching' | 'selected';
  group: 'records' | 'titles';
  format: 'json' | 'markdown';
}

export interface HistoryExportModalProps {
  open: boolean;
  matchingCount: number;
  selectedCount: number;
  matchingEnabled: boolean;
  selectedEnabled: boolean;
  exporting: boolean;
  pageFilterActive: boolean;
  blocked: boolean;
}

/**
 * Represents a help guide choice item on the help index page.
 */
export interface HelpChoice {
  /** Sequential number for the guide */
  number: number;
  /** Title of the help guide */
  title: string;
  /** Description text explaining what the guide covers */
  text: string;
  /** Optional URL path to the guide (undefined if not available yet) */
  url?: string;
}

/**
 * Represents a custom GUID definition.
 */
export interface CustomGUID {
  /** Unique GUID identifier/name */
  id?: string;
  /** GUID name (prefixed with guid_) */
  name: string;
  /** GUID type (currently only 'string' supported) */
  type: string;
  /** Description of what this GUID represents */
  description: string;
  /** Validation configuration */
  validator: {
    /** Regex pattern for validation */
    pattern: string;
    /** Example value for display */
    example: string;
    /** Test cases for validation */
    tests: {
      /** Values that should match the pattern */
      valid: Array<string>;
      /** Values that should NOT match the pattern */
      invalid: Array<string>;
    };
  };
}

/**
 * Represents a client GUID link mapping.
 */
export interface CustomLink {
  /** Unique link identifier */
  id?: string;
  /** Client type (e.g., 'plex', 'jellyfin', 'emby') */
  type: string;
  /** GUID mapping configuration */
  map: {
    /** Source client GUID */
    from: string;
    /** Target WatchState/custom GUID */
    to: string;
  };
  /** Optional text replacement (for Plex legacy agents) */
  replace?: {
    /** Text to search for */
    from: string;
    /** Text to replace with */
    to: string;
  };
  /** Client-specific options */
  options?: {
    /** Whether this is a Plex legacy agent */
    legacy?: boolean;
  };
}

/**
 * Extended backend interface for the backends index page with sync info and URLs.
 */
export interface BackendWithSync extends Backend {
  /** Backend URLs for webhooks and other operations */
  urls?: {
    /** Webhook URL for this backend */
    webhook: string;
  };
}

/**
 * Represents a user item from the /backend/{backend}/users API endpoint.
 */
export interface BackendUserItem {
  /** Unique user identifier */
  id: string | number;
  /** User display name */
  name: string;
  /** Whether the user has admin privileges */
  admin: boolean;
  /** Whether the user is a guest (optional for some backends) */
  guest?: boolean;
  /** Whether the user is hidden (optional for some backends) */
  hidden?: boolean;
  /** Whether the user is restricted (optional for some backends) */
  restricted?: boolean;
  /** Whether the user is disabled (optional for some backends) */
  disabled?: boolean;
  /** Last updated timestamp (ISO string, or special values like 'external_user' or 'never') */
  updatedAt?: string;
}

/**
 * Library item structure from /api/backend/{backend}/library endpoint.
 */
export interface LibraryItem {
  /** Unique library ID */
  id: string | number;
  /** Library title/name */
  title: string;
  /** Library type (e.g., 'Movie', 'TV Shows', etc.) */
  type: string;
  /** Whether this library type is supported by WatchState */
  supported: boolean;
  /** Whether this library is ignored during sync */
  ignored: boolean;
  /** Backend agent used for this library */
  agent?: string;
  /** Scanner type used for this library */
  scanner?: string;
  /** Web URL for viewing the library */
  webUrl?: string;
}

/**
 * Mismatched item structure from /api/backend/{backend}/mismatched endpoint.
 */
export interface MismatchedItem {
  poster?: string | null;
  /** Item title */
  title: string;
  /** Item type (e.g., 'Movie', 'Series', etc.) */
  type: string;
  /** Library name where the item is found */
  library: string;
  /** Release year */
  year?: number;
  /** File system path to the item */
  path?: string;
  /** Web URL for viewing the item */
  webUrl?: string;
  /** Match percentage (0-100) indicating confidence level */
  percent: number;
  /** UI state: Whether to show full item details */
  showItem?: boolean;
}

export interface UnmatchedItem {
  poster?: string | null;
  id?: string | number;
  /** Item title */
  title: string;
  /** Item type (e.g., 'Movie', 'Series', etc.) */
  type?: string;
  /** Library name where the item is found */
  library?: string;
  /** Release year */
  year?: number;
  /** File system path to the item */
  path?: string;
  /** Web URL for viewing the item */
  webUrl?: string;
  /** Alternative URL for the item */
  url?: string;
}

/**
 * Represents an active session item from backend sessions endpoint.
 */
export interface SessionItem {
  /** The unique session ID */
  id: string;
  /** Backend name that reported this session */
  backend: string;
  /** User name */
  user_name: string;
  /** Session state (e.g., 'playing', 'paused') */
  session_state: string;
  /** Title of the content being played */
  item_title: string;
  /** Content ID in the backend */
  item_id: string | number;
  /** Current playback position/offset in milliseconds */
  item_offset_at: number;
  /** When the session was last updated */
  updated_at: string;
}

/**
 * Represents a stale item from the backend stale endpoint.
 * These are items that exist in the local database but no longer exist in the remote backend library.
 */
export type StaleItem = MediaItemWithBackends & {};

/**
 * UI state extension for expandable/collapsible content items.
 */
export interface ExpandableUIState {
  /** UI: Whether to expand the title field */
  expand_title?: boolean;
  /** UI: Whether to expand the path field */
  expand_path?: boolean;
  /** UI: Whether to show raw data */
  showRawData?: boolean;
}

/**
 * Common UI state for items with loading and error states.
 */
export interface UILoadingState {
  /** Whether the item is currently loading */
  isLoading?: boolean;
  /** Whether the item is expanded */
  isExpanded?: boolean;
  /** Error message if any */
  errorMessage?: string;
  /** Whether to show additional details */
  showDetails?: boolean;
}

/**
 * Generic form validation error structure.
 */
export interface FormValidationErrors<T> {
  /** Field-specific error messages */
  fields: Partial<Record<keyof T, string>>;
  /** General form error message */
  general?: string;
}

/**
 * Generic form state wrapper for any data type.
 */
export interface FormState<T> {
  /** Form data */
  data: T;
  /** Validation errors */
  errors: FormValidationErrors<T>;
  /** Whether the form has been submitted */
  isSubmitted: boolean;
  /** Whether the form has unsaved changes */
  isDirty: boolean;
  /** Whether the form is currently submitting */
  isSubmitting: boolean;
}

/**
 * Counts information for stale item's comparison.
 */
export interface StaleCounts {
  /** Number of items in remote backend library */
  remote: number;
  /** Number of items in local database for this library */
  local: number;
  /** Number of stale items (local items not in remote) */
  stale: number;
}

/**
 * Backend information for stale item's response.
 */
export interface StaleBackendInfo {
  /** Backend name */
  name: string;
  /** Library information */
  library?: LibraryItem;
}

/**
 * API response structure for backend stale endpoint.
 */
export interface StaleResponse {
  /** Array of stale items */
  items: Array<StaleItem>;
  /** Backend and library information */
  backend: StaleBackendInfo;
  /** Count statistics */
  counts: StaleCounts;
}

/**
 * Backend spec option definition from /api/backends/spec endpoint.
 */
export interface BackendSpecOption {
  /** The option key (without 'options.' prefix) */
  key: string;
  /** Description of what this option does */
  description: string;
  /** Data type expected for this option */
  type?: string;
  /** Whether this option is deprecated */
  deprecated?: boolean;
}

/**
 * Plex OAuth authentication data from /api/backends/plex/generate endpoint.
 */
export interface PlexOAuthData {
  /** OAuth authentication ID */
  id: string;
  /** OAuth code for authentication */
  code: string;
  /** Plex client identifier */
  'X-Plex-Client-Identifier': string;
  /** Plex product name */
  'X-Plex-Product': string;
}

/**
 * Plex OAuth token response from /api/backends/plex/check endpoint.
 */
export interface PlexOAuthTokenResponse {
  /** The authentication token received from Plex */
  authToken?: string;
}

/**
 * Backend access token response from /api/backends/accesstoken endpoint.
 */
export interface BackendAccessTokenResponse {
  /** Access token for the backend */
  accesstoken?: string;
  /** Backend user ID */
  user?: string;
  /** Backend identifier */
  identifier?: string;
}

/**
 * Backend UUID response from /api/backends/uuid endpoint.
 */
export interface BackendUuidResponse {
  /** Backend identifier */
  identifier: string;
}

/**
 * Input item for file diff visualization component.
 * Represents a backend and its associated file path.
 */
export interface FileDiffInput {
  /** Backend name (e.g., 'plex', 'jellyfin') */
  backend: string;
  /** File path for this backend */
  file: string;
}

/**
 * Represents a path segment with highlighting information.
 */
export interface FileDiffPathSegment {
  /** The path segment text */
  segment: string;
  /** Whether this segment is different from the reference */
  isDifferent: boolean;
}

/**
 * Represents a line in the GitHub-style diff view.
 */
export interface FileDiffLine {
  /** Line number in the reference file (if applicable) */
  lineNumber?: number;
  /** Type of diff line */
  type: 'context' | 'reference' | 'addition' | 'deletion' | 'modification';
  /** The text content of this line */
  content: string;
  /** Backend name for this line (for additions/deletions/modifications) */
  backend?: string;
  /** Additional CSS classes for styling */
  cssClass?: string;
  /** Path segments with difference highlighting (for path diff lines) */
  pathSegments?: Array<FileDiffPathSegment>;
}

/**
 * Represents a chunk/hunk of differences in GitHub-style diff.
 */
export interface FileDiffChunk {
  /** Reference file line number where this chunk starts */
  referenceStart: number;
  /** Number of lines in reference for this chunk */
  referenceLines: number;
  /** Array of diff lines in this chunk */
  lines: Array<FileDiffLine>;
  /** Header text for this chunk (e.g., "@@ -1,3 +1,4 @@") */
  header: string;
}

/**
 * Result of GitHub-style file diff computation.
 */
export interface FileDiffResult {
  /** The reference file path chosen as baseline */
  referencePath: string;
  /** Backend name that provides the reference */
  referenceBackend: string;
  /** Array of diff chunks showing changes */
  chunks: Array<FileDiffChunk>;
  /** Whether any differences were found */
  hasDifferences: boolean;
  /** Summary statistics */
  stats: {
    /** Total lines added */
    additions: number;
    /** Total lines deleted */
    deletions: number;
    /** Total lines modified */
    modifications: number;
  };
  /** Reference path segments showing common vs different parts */
  referenceSegments: Array<FileDiffPathSegment>;
}

/**
 * OpenAPI local reference.
 */
export interface OpenAPIReference {
  $ref: string;
}

/**
 * OpenAPI example payload.
 */
export interface OpenAPIExample {
  summary?: string;
  description?: string;
  value?: JsonValue | string;
}

/**
 * OpenAPI schema object used by the help route browser.
 */
export interface OpenAPISchema {
  title?: string;
  type?: string;
  format?: string;
  description?: string;
  nullable?: boolean;
  enum?: Array<JsonPrimitive>;
  properties?: Record<string, OpenAPISchema | OpenAPIReference>;
  required?: Array<string>;
  items?: OpenAPISchema | OpenAPIReference;
  allOf?: Array<OpenAPISchema | OpenAPIReference>;
  oneOf?: Array<OpenAPISchema | OpenAPIReference>;
  anyOf?: Array<OpenAPISchema | OpenAPIReference>;
  additionalProperties?: boolean | OpenAPISchema | OpenAPIReference;
  example?: JsonValue | string;
}

/**
 * OpenAPI media content definition.
 */
export interface OpenAPIMediaType {
  schema?: OpenAPISchema | OpenAPIReference;
  example?: JsonValue | string;
  examples?: Record<string, OpenAPIExample>;
}

/**
 * OpenAPI parameter definition.
 */
export interface OpenAPIParameter {
  name?: string;
  in?: string;
  description?: string;
  required?: boolean;
  deprecated?: boolean;
  schema?: OpenAPISchema | OpenAPIReference;
  style?: string;
  explode?: boolean;
  example?: JsonValue | string;
  examples?: Record<string, OpenAPIExample>;
}

/**
 * OpenAPI request body definition.
 */
export interface OpenAPIRequestBody {
  description?: string;
  required?: boolean;
  content?: Record<string, OpenAPIMediaType>;
}

/**
 * OpenAPI header definition.
 */
export interface OpenAPIHeader {
  description?: string;
  required?: boolean;
  schema?: OpenAPISchema | OpenAPIReference;
}

/**
 * OpenAPI response definition.
 */
export interface OpenAPIResponse {
  description?: string;
  headers?: Record<string, OpenAPIHeader | OpenAPIReference>;
  content?: Record<string, OpenAPIMediaType>;
}

/**
 * OpenAPI components used by the local spec browser.
 */
export interface OpenAPIComponents {
  schemas?: Record<string, OpenAPISchema>;
  responses?: Record<string, OpenAPIResponse | OpenAPIReference>;
  parameters?: Record<string, OpenAPIParameter | OpenAPIReference>;
  requestBodies?: Record<string, OpenAPIRequestBody | OpenAPIReference>;
  headers?: Record<string, OpenAPIHeader | OpenAPIReference>;
}

/**
 * OpenAPI document used by the help route browser.
 */
export interface OpenAPIDocument {
  openapi: string;
  info: {
    title: string;
    version?: string;
    description?: string;
  };
  paths?: Record<string, OpenAPIPathItem>;
  components?: OpenAPIComponents;
}

/**
 * OpenAPI operation shape used for listing backend routes.
 */
export interface OpenAPIOperation {
  summary?: string;
  description?: string;
  operationId?: string;
  tags?: Array<string>;
  deprecated?: boolean;
  parameters?: Array<OpenAPIParameter | OpenAPIReference>;
  requestBody?: OpenAPIRequestBody | OpenAPIReference;
  responses?: Record<string, OpenAPIResponse | OpenAPIReference>;
}

/**
 * OpenAPI path item shape used for listing methods per route.
 */
export interface OpenAPIPathItem {
  summary?: string;
  description?: string;
  parameters?: Array<OpenAPIParameter | OpenAPIReference>;
  get?: OpenAPIOperation;
  put?: OpenAPIOperation;
  post?: OpenAPIOperation;
  delete?: OpenAPIOperation;
  options?: OpenAPIOperation;
  head?: OpenAPIOperation;
  patch?: OpenAPIOperation;
  trace?: OpenAPIOperation;
}

/**
 * Backend spec keys exposed by the OpenAPI browser.
 */
export type OpenAPIBackendKey = 'plex' | 'jellyfin' | 'emby';

/**
 * Summarized OpenAPI parameter used by the route browser and the "try it out" modal.
 */
export interface OpenAPIRouteParameter {
  key: string;
  name: string;
  location: string;
  description: string;
  required: boolean;
  schemaSummary: string;
  shape: string;
  schemaType: string;
  schemaFormat: string;
  schemaEnum: Array<string>;
  example: string;
}

/**
 * Summarized OpenAPI request body used by the route browser and the "try it out" modal.
 */
export interface OpenAPIRouteRequestBody {
  description: string;
  required: boolean;
  mediaType: string;
  schemaSummary: string;
  shape: string;
  example: string;
}

/**
 * Flattened OpenAPI operation used by the route browser and the "try it out" modal.
 */
export interface OpenAPIRouteEntry {
  key: string;
  method: string;
  path: string;
  summary: string;
  operationId: string;
  tags: Array<string>;
  deprecated: boolean;
  parameters: Array<OpenAPIRouteParameter>;
  requestBody: OpenAPIRouteRequestBody | null;
}

/**
 * Request side of the proxy exchange envelope returned by /backend/{name}/proxy.
 */
export interface ProxyExchangeRequest {
  method: string;
  url: string;
  headers: Record<string, string>;
}

/**
 * Response side of the proxy exchange envelope returned by /backend/{name}/proxy.
 */
export interface ProxyExchangeResponse {
  status: number;
  headers: Record<string, string>;
  body: string;
}

/**
 * Exchange envelope returned by the backend proxy and the system URL checker.
 *
 * Matches the shape produced by {@link https://watchstate.dev/api POST /v1/api/backend/{name}/proxy}
 * and POST /v1/api/system/url/check, so the same response viewer can render either payload.
 */
export interface ProxyExchange {
  request: ProxyExchangeRequest;
  response: ProxyExchangeResponse;
}

/**
 * System report response from /api/system/report endpoint.
 */
export interface SystemReport {
  /** ISO 8601 generation timestamp */
  generated_at: string;
  /** System runtime information */
  system: SystemReportSystem;
  /** List of configured user names */
  users: Array<string>;
  /** Backend diagnostics */
  backends: Array<SystemReportBackend>;
  /** Log suppression rules */
  suppression: SystemReportSuppression;
  /** Scheduled tasks */
  tasks: Array<SystemReportTask>;
  /** Recent log entries grouped by type and day */
  logs: Array<SystemReportLog>;
}

/**
 * System runtime info block.
 */
export interface SystemReportSystem {
  version: string;
  sha: string;
  build: string;
  branch: string;
  php_version: string;
  sapi: string;
  timezone: string;
  data_path: string;
  temp_path: string;
  database_migrated: boolean;
  env_file_exists: boolean;
  scheduler_running: boolean;
  scheduler_message: string;
  in_container: boolean;
}

/**
 * Backend diagnostics entry.
 */
export interface SystemReportBackend {
  name: string;
  user: string;
  type: string;
  version: string | null;
  https: boolean;
  has_uuid: boolean;
  has_user: boolean;
  export: {
    enabled: boolean;
    last_sync: number | null;
    playlist_last_sync: number | null;
  };
  import: {
    enabled: boolean;
    metadata_refresh: boolean;
    last_sync: number | null;
    playlist_last_sync: number | null;
  };
  options: Record<string, unknown>;
  sample_entries?: Array<Record<string, unknown>>;
}

/**
 * Log suppression rules block.
 */
export interface SystemReportSuppression {
  file_exists: boolean;
  rules: Record<string, unknown> | null;
  error: string | null;
}

/**
 * Scheduled task entry.
 */
export interface SystemReportTask {
  name: string;
  enabled: boolean;
  args: string | null;
  timer: string | null;
  next_run: string | null;
  error: string | null;
}

/**
 * Log section grouped by type (merging today and yesterday).
 */
export interface SystemReportLog {
  /** Log type: 'app', 'access', or 'task' */
  type: string;
  entries: Array<SystemReportLogEntry>;
}

/**
 * Individual log entry in a report log section.
 */
export interface SystemReportLogEntry {
  datetime: string;
  level: string;
  logger: string;
  message: string;
  separator?: boolean;
}
