import React from 'react';
import { Link } from 'react-router-dom';
import { ArrowLeft, ShieldQuestion } from 'lucide-react';

export const NotFoundPage: React.FC = () => (
  <div className="cust-page flex items-center justify-center">
    <div className="cust-card max-w-md w-full">
      <div className="cust-card-body text-center space-y-4 py-10">
        <div className="w-14 h-14 mx-auto rounded-2xl bg-indigo-50 dark:bg-indigo-950/50 text-indigo-600 dark:text-indigo-300 flex items-center justify-center">
          <ShieldQuestion className="w-7 h-7" />
        </div>
        <div>
          <p className="text-xs font-bold uppercase tracking-widest text-indigo-600 dark:text-indigo-400">
            Error 404
          </p>
          <h1 className="text-xl font-extrabold text-slate-900 dark:text-white mt-1">
            Page Not Found
          </h1>
          <p className="text-sm text-slate-500 dark:text-slate-400 mt-1">
            The requested route does not exist or has moved.
          </p>
        </div>
        <div className="pt-2">
          <Link to="/dashboard" className="cust-btn cust-btn--primary">
            <ArrowLeft />
            <span>Return to Dashboard</span>
          </Link>
        </div>
      </div>
    </div>
  </div>
);
