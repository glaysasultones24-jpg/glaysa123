<?php
/**
 * Centralized Logging System
 * Handles all application logging with proper levels and formatting
 */

class Logger {
    const LEVEL_DEBUG = 'DEBUG';
    const LEVEL_INFO = 'INFO';
    const LEVEL_WARNING = 'WARNING';
    const LEVEL_ERROR = 'ERROR';
    const LEVEL_CRITICAL = 'CRITICAL';

    private $logDir;
    private $currentLevel;
    private $levels = ['DEBUG' => 0, 'INFO' => 1, 'WARNING' => 2, 'ERROR' => 3, 'CRITICAL' => 4];

    public function __construct($logDir = null, $level = 'ERROR') {
        $this->logDir = $logDir ?: LOG_DIR;
        $this->currentLevel = $level;
        $this->ensureLogDirectory();
    }

    /**
     * Ensure log directory exists and is writable
     */
    private function ensureLogDirectory() {
        if (!is_dir($this->logDir)) {
            mkdir($this->logDir, 0755, true);
        }
    }

    /**
     * Get log file path for today
     */
    private function getLogFilePath() {
        return $this->logDir . date('Y-m-d') . '.log';
    }

    /**
     * Log a message
     */
    public function log($level, $message, $context = []) {
        // Check if this level should be logged
        if ($this->levels[$level] < $this->levels[$this->currentLevel]) {
            return;
        }

        $timestamp = date('Y-m-d H:i:s');
        $contextStr = !empty($context) ? ' | ' . json_encode($context) : '';
        $logMessage = "[$timestamp] [$level] $message$contextStr\n";

        // Write to file
        $logFile = $this->getLogFilePath();
        @file_put_contents($logFile, $logMessage, FILE_APPEND | LOCK_EX);
    }

    /**
     * Convenience methods
     */
    public function debug($message, $context = []) {
        $this->log(self::LEVEL_DEBUG, $message, $context);
    }

    public function info($message, $context = []) {
        $this->log(self::LEVEL_INFO, $message, $context);
    }

    public function warning($message, $context = []) {
        $this->log(self::LEVEL_WARNING, $message, $context);
    }

    public function error($message, $context = []) {
        $this->log(self::LEVEL_ERROR, $message, $context);
    }

    public function critical($message, $context = []) {
        $this->log(self::LEVEL_CRITICAL, $message, $context);
    }

    /**
     * Log security event
     */
    public function security($event, $details = []) {
        $this->log(self::LEVEL_WARNING, "SECURITY: $event", $details);
    }

    /**
     * Log database query (debug only)
     */
    public function query($sql, $params = []) {
        $this->debug("DB Query: $sql", ['params' => $params]);
    }
}

// Create global logger instance
$logger = new Logger(LOG_DIR, LOG_LEVEL);
?>
