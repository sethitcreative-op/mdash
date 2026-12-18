import React from 'react';

export type DatePresetKey = 'all' | 'today' | '7d' | 'month' | '';

interface DatePresetFilterProps {
  startDate: string;
  endDate: string;
  activePreset: DatePresetKey;
  onApplyPreset: (preset: 'all' | 'today' | '7d' | 'month') => void;
  onStartDateChange: (val: string) => void;
  onEndDateChange: (val: string) => void;
  ariaLabel?: string;
}

/** Shared quick date preset bar (`All`, `Today`, `7D`, `Month`) + `From → To` inputs. */
export const DatePresetFilter: React.FC<DatePresetFilterProps> = ({
  startDate,
  endDate,
  activePreset,
  onApplyPreset,
  onStartDateChange,
  onEndDateChange,
  ariaLabel = 'Filter by date range',
}) => {
  const presets: Array<{ key: 'all' | 'today' | '7d' | 'month'; label: string }> = [
    { key: 'all', label: 'All dates' },
    { key: 'today', label: 'Today' },
    { key: '7d', label: '7D' },
    { key: 'month', label: 'Month' },
  ];

  return (
    <div className="log-date-controls" aria-label={ariaLabel}>
      <div className="log-presets" role="group" aria-label="Quick date presets">
        {presets.map((p) => (
          <button
            key={p.key}
            type="button"
            onClick={() => onApplyPreset(p.key)}
            className={`log-preset-btn${activePreset === p.key ? ' is-active' : ''}`}
          >
            {p.label}
          </button>
        ))}
      </div>

      <div className="cust-date-range">
        <span className="cust-date-range__label">From</span>
        <input
          type="date"
          value={startDate}
          onChange={(e) => onStartDateChange(e.target.value)}
          aria-label="Start date"
        />
        <span className="cust-date-range__arrow" aria-hidden="true">→</span>
        <span className="cust-date-range__label">To</span>
        <input
          type="date"
          value={endDate}
          onChange={(e) => onEndDateChange(e.target.value)}
          aria-label="End date"
        />
      </div>
    </div>
  );
};
