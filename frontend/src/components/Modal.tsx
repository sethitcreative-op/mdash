import React, { useEffect } from 'react';
import { X, Sparkles } from 'lucide-react';

interface ModalProps {
  open: boolean;
  onClose: () => void;
  title: string;
  subtitle?: string;
  size?: 'sm' | 'md' | 'lg' | 'xl' | '2xl' | '3xl';
  children: React.ReactNode;
  footer?: React.ReactNode;
  /** Optional header icon (rendered inside the gradient icon chip). */
  icon?: React.ReactNode;
  /** Gradient family of the header icon chip. */
  tone?: 'indigo' | 'teal' | 'amber' | 'pink' | 'rose';
  /** Disable Escape-key closing when a child modal is stacked on top. */
  disableEscape?: boolean;
}

const SIZE_MAP: Record<string, string> = {
  sm: 'max-w-md',
  md: 'max-w-xl',
  lg: 'max-w-3xl',
  xl: 'max-w-5xl',
  '2xl': 'max-w-[82rem]',
  '3xl': 'max-w-[94vw] xl:max-w-[1440px]',
};

const TONE_CLASS: Record<string, string> = {
  indigo: '',
  teal: 'cust-modal__icon--teal',
  amber: 'cust-modal__icon--amber',
  pink: 'cust-modal__icon--pink',
  rose: 'cust-modal__icon--rose',
};

export const Modal: React.FC<ModalProps> = ({
  open,
  onClose,
  title,
  subtitle,
  size = 'lg',
  children,
  footer,
  icon,
  tone = 'indigo',
  disableEscape = false,
}) => {
  useEffect(() => {
    if (!open || disableEscape) return;
    const onKey = (e: KeyboardEvent) => {
      if (e.key === 'Escape') onClose();
    };
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  }, [open, disableEscape, onClose]);

  if (!open) return null;

  return (
    <div className="cust-modal cust-modal-backdrop">
      <div className={`cust-modal__panel ${SIZE_MAP[size] || SIZE_MAP.lg}`} role="dialog" aria-modal="true" aria-label={title}>
        <div className="cust-modal__header">
          <div className="cust-modal__heading">
            <span className={`cust-modal__icon ${TONE_CLASS[tone] || ''}`}>{icon || <Sparkles />}</span>
            <div className="min-w-0">
              <h3 className="cust-modal__title">{title}</h3>
              {subtitle && <p className="cust-modal__sub">{subtitle}</p>}
            </div>
          </div>
          <button type="button" onClick={onClose} className="cust-modal__close" aria-label="Close modal">
            <X className="w-4 h-4" />
          </button>
        </div>
        <div className="cust-modal__body erp-scroll-thin">{children}</div>
        {footer && <div className="cust-modal__footer">{footer}</div>}
      </div>
    </div>
  );
};
