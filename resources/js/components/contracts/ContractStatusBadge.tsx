import { statusLabel } from '@/contracts/model';
import { cn } from '@/lib/utils';

interface ContractStatusBadgeProps {
  status: string;
  className?: string | undefined;
}

const TONES: Record<string, string> = {
  active: 'border-green-300 bg-green-50 text-green-900 dark:border-green-700 dark:bg-green-950 dark:text-green-100',
  pending: 'border-sky-300 bg-sky-50 text-sky-900 dark:border-sky-700 dark:bg-sky-950 dark:text-sky-100',
  expiring: 'border-amber-300 bg-amber-50 text-amber-900 dark:border-amber-700 dark:bg-amber-950 dark:text-amber-100',
  terminated: 'border-red-300 bg-red-50 text-red-900 dark:border-red-700 dark:bg-red-950 dark:text-red-100',
};

const NEUTRAL = 'border-gray-300 bg-gray-50 text-gray-800 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100';

/** A contract's status as a word, never as colour alone. */
export default function ContractStatusBadge({ status, className }: ContractStatusBadgeProps) {
  return (
    <span
      className={cn(
        'inline-flex w-fit shrink-0 items-center whitespace-nowrap rounded-full border px-2 py-0.5 text-xs font-medium',
        TONES[status] ?? NEUTRAL,
        className,
      )}
    >
      {statusLabel(status)}
    </span>
  );
}
