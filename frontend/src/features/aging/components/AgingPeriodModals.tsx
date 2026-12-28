import React from 'react';
import { AlertTriangle, CalendarClock, Lock, Unlock } from 'lucide-react';
import { Modal } from '../../../components/Modal';
import type { OverrideModalState } from '../agingHelpers';

interface AgingPeriodModalsProps {
  monthLabel: string;
  busyPeriod: boolean;
  closeOpen: boolean;
  onCloseCloseModal: () => void;
  onConfirmCloseMonth: () => void;
  reopenOpen: boolean;
  universalPwd: string;
  onUniversalPwdChange: (val: string) => void;
  reopenReason: string;
  onReopenReasonChange: (val: string) => void;
  onCloseReopenModal: () => void;
  onConfirmReopenMonth: (e: React.FormEvent) => void;
  overrideModal: OverrideModalState;
  overrideReason: string;
  onOverrideDueChange: (due: string) => void;
  onOverrideReasonChange: (reason: string) => void;
  onCloseOverrideModal: () => void;
  onConfirmOverrideDue: (e: React.FormEvent) => void;
}

export const AgingPeriodModals: React.FC<AgingPeriodModalsProps> = ({
  monthLabel,
  busyPeriod,
  closeOpen,
  onCloseCloseModal,
  onConfirmCloseMonth,
  reopenOpen,
  universalPwd,
  onUniversalPwdChange,
  reopenReason,
  onReopenReasonChange,
  onCloseReopenModal,
  onConfirmReopenMonth,
  overrideModal,
  overrideReason,
  onOverrideDueChange,
  onOverrideReasonChange,
  onCloseOverrideModal,
  onConfirmOverrideDue,
}) => {
  return (
    <>
      <Modal
        open={closeOpen}
        onClose={() => {
          if (!busyPeriod) onCloseCloseModal();
        }}
        title={`Close & Freeze ${monthLabel}`}
        subtitle="Confirm locking this accounting period"
        size="sm"
        icon={<AlertTriangle />}
        tone="amber"
        footer={
          <>
            <button
              type="button"
              disabled={busyPeriod}
              onClick={onCloseCloseModal}
              className="cust-btn cust-btn--secondary"
            >
              Cancel
            </button>
            <button
              type="button"
              disabled={busyPeriod}
              onClick={onConfirmCloseMonth}
              className="cust-btn cust-btn--amber"
            >
              <Lock />
              <span>{busyPeriod ? 'Closing...' : 'Close & Freeze'}</span>
            </button>
          </>
        }
      >
        <div className="cust-warning-banner">
          <AlertTriangle className="w-4 h-4 shrink-0 mt-0.5" />
          <span>
            Closing and freezing <strong>{monthLabel}</strong> locks its aging balances as a snapshot. Reopening
            later requires the Universal Password.
          </span>
        </div>
      </Modal>

      <Modal
        open={reopenOpen}
        onClose={() => {
          if (!busyPeriod) onCloseReopenModal();
        }}
        title={`Reopen ${monthLabel}`}
        subtitle="Enter Universal Password to unlock this closed accounting period"
        size="sm"
        icon={<Unlock />}
        tone="amber"
        footer={
          <>
            <button type="button" onClick={onCloseReopenModal} disabled={busyPeriod} className="cust-btn cust-btn--secondary">
              Cancel
            </button>
            <button
              type="submit"
              form="reopen-month-form"
              disabled={busyPeriod}
              className="cust-btn cust-btn--amber"
            >
              Reopen Month
            </button>
          </>
        }
      >
        <form id="reopen-month-form" onSubmit={onConfirmReopenMonth} className="space-y-4">
          <div className="cust-warning-banner">
            <AlertTriangle className="w-4 h-4 shrink-0 mt-0.5" />
            <span>
              Reopening unlocks the frozen snapshot for <strong>{monthLabel}</strong> and allows live recalculations.
            </span>
          </div>

          <div>
            <label htmlFor="ar-universal-pwd" className="cust-label">
              Universal Password <span className="cust-req">*</span>
            </label>
            <input
              id="ar-universal-pwd"
              type="password"
              required
              placeholder="Universal Password"
              value={universalPwd}
              onChange={(e) => onUniversalPwdChange(e.target.value)}
              className="cust-input"
              autoFocus
            />
          </div>

          <div>
            <label htmlFor="ar-reopen-reason" className="cust-label">
              Reason for Audit Log <span className="cust-req">*</span>
            </label>
            <input
              id="ar-reopen-reason"
              type="text"
              required
              placeholder="Reason for reopening period *"
              value={reopenReason}
              onChange={(e) => onReopenReasonChange(e.target.value)}
              className="cust-input"
            />
          </div>
        </form>
      </Modal>

      <Modal
        open={overrideModal.open}
        onClose={() => {
          if (!busyPeriod) onCloseOverrideModal();
        }}
        title={`Override Due Date (${overrideModal.invNo})`}
        subtitle="Adjust invoice due date with a mandatory audit log reason"
        size="sm"
        icon={<CalendarClock />}
        tone="indigo"
        footer={
          <>
            <button type="button" onClick={onCloseOverrideModal} disabled={busyPeriod} className="cust-btn cust-btn--secondary">
              Cancel
            </button>
            <button
              type="submit"
              form="override-due-form"
              disabled={busyPeriod}
              className="cust-btn cust-btn--primary"
            >
              Save Override
            </button>
          </>
        }
      >
        <form id="override-due-form" onSubmit={onConfirmOverrideDue} className="space-y-4">
          <div>
            <label htmlFor="ar-override-due" className="cust-label">
              New Due Date
            </label>
            <input
              id="ar-override-due"
              type="date"
              value={overrideModal.due}
              onChange={(e) => onOverrideDueChange(e.target.value)}
              className="cust-input"
            />
          </div>

          <div>
            <label htmlFor="ar-override-reason" className="cust-label">
              Reason for Audit Log <span className="cust-req">*</span>
            </label>
            <input
              id="ar-override-reason"
              type="text"
              required
              placeholder="Reason for audit log *"
              value={overrideReason}
              onChange={(e) => onOverrideReasonChange(e.target.value)}
              className="cust-input"
            />
          </div>
        </form>
      </Modal>
    </>
  );
};
