import { stateLabel, type StateTone, stateTone } from '@/agreements/model';
import { cn } from '@/lib/utils';

const TONE_CLASSES: Record<StateTone, string> = {
  neutral: 'border-gray-300 bg-gray-50 text-gray-800 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100',
  progress: 'border-blue-300 bg-blue-50 text-blue-900 dark:border-blue-700 dark:bg-blue-950 dark:text-blue-100',
  success: 'border-green-300 bg-green-50 text-green-900 dark:border-green-700 dark:bg-green-950 dark:text-green-100',
  danger: 'border-red-300 bg-red-50 text-red-900 dark:border-red-700 dark:bg-red-950 dark:text-red-100',
  muted: 'border-gray-200 bg-transparent text-gray-600 dark:border-gray-700 dark:text-gray-300',
};

interface StateBadgeProps {
  state: string;
  className?: string | undefined;
}

/** An envelope's state as a word, never as colour alone. */
export default function StateBadge({ state, className }: StateBadgeProps) {
  return (
    <span
      className={cn(
        'inline-flex w-fit shrink-0 items-center whitespace-nowrap rounded-full border px-2 py-0.5 text-xs font-medium',
        TONE_CLASSES[stateTone(state)],
        className,
      )}
    >
      {stateLabel(state)}
    </span>
  );
}
