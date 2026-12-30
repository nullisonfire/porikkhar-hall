// Shared exam-style option tiles (.option class, same look as the exam
// runner) for read-only answer review: question bank / wrong /
// favourites reveal, and the /results/{attempt_id} review. Correct
// tiles go green with a check, the user's wrong pick red with an x;
// unanswered questions simply show the correct tile(s) highlighted.
import { useApp } from '../context/AppContext';
import { MathText, SafeImage } from './ui';
import { Icon } from './icons';

export interface OptionTileItem {
  id: string;
  text: string;
  imageUrl?: string;
}

const KEYS_BN = ['ক', 'খ', 'গ', 'ঘ', 'ঙ', 'চ', 'ছ', 'জ', 'ঝ', 'ঞ'];
const KEYS_EN = 'ABCDEFGHIJ';

export function OptionTiles({ options, selectedIds, correctIds, reveal = true }: {
  options: OptionTileItem[];
  selectedIds?: Iterable<string>;
  correctIds?: Iterable<string>;
  /** False hides correctness/selection styling (pre-reveal bank state). */
  reveal?: boolean;
}) {
  const { t, locale } = useApp();
  const selected = new Set(selectedIds ?? []);
  const correct = new Set(correctIds ?? []);
  if (options.length === 0) return null;
  return (
    <div className="options-list u-mt-4" role="list">
      {options.map((o, i) => {
        const isCorrect = reveal && correct.has(o.id);
        const isSelected = reveal && selected.has(o.id);
        const key = locale === 'bn'
          ? KEYS_BN[i] ?? String(i + 1)
          : KEYS_EN[i] ?? String(i + 1);
        return (
          <div key={o.id || i} role="listitem"
            className={`option${isCorrect ? ' practice-correct'
              : isSelected ? ' practice-wrong' : ''}`}
            style={{ cursor: 'default' }}
            aria-label={isCorrect ? t('result.correctAnswer')
              : isSelected ? t('result.yourAnswer') : undefined}>
            <span className="key" aria-hidden="true">{key}</span>
            <span className="u-grow">
              <MathText text={o.text} />
              {o.imageUrl && (
                <SafeImage src={o.imageUrl} alt={t('exam.optionImageAlt')} />
              )}
              {isSelected && (
                <span className="u-text-2"> ({t('result.yourAnswer')})</span>
              )}
              {isCorrect && !isSelected && selected.size > 0 && (
                <span className="u-text-2"> ({t('result.correctAnswer')})</span>
              )}
            </span>
            {isCorrect && <Icon name="checkCircle" size={19} />}
            {isSelected && !isCorrect && <Icon name="x" size={19} />}
          </div>
        );
      })}
    </div>
  );
}

/** Numeric review as tiles: your answer (green if right, red if wrong,
 *  neutral "no answer" when skipped) beside the correct answer with
 *  unit/tolerance. Correct tile is omitted when the user was right and
 *  `hideCorrectWhenRight` is set (results page keeps it simple). */
export function NumericAnswerTiles({ yourValue, correctValue, unit, tolerance, isCorrect }: {
  yourValue: string;
  correctValue: string;
  unit?: string;
  tolerance?: string;
  isCorrect: boolean | null;
}) {
  const { t } = useApp();
  const answered = yourValue !== '';
  const right = isCorrect === true;
  const showCorrect = correctValue !== '' && !right;
  const tol = tolerance && Number(tolerance) > 0 ? tolerance : '';
  return (
    <div className="options-list u-mt-4" role="list">
      <div role="listitem"
        className={`option${answered && right ? ' practice-correct'
          : answered ? ' practice-wrong' : ''}`}
        style={{ cursor: 'default' }}>
        <span className="key" aria-hidden="true">
          <Icon name={answered && right ? 'check' : answered ? 'x' : 'eyeOff'} size={15} />
        </span>
        <span className="u-grow num">
          {answered
            ? t('result.yourNumeric', { value: yourValue })
            : t('result.noAnswer')}
        </span>
        {answered && right && <Icon name="checkCircle" size={19} />}
        {answered && !right && <Icon name="x" size={19} />}
      </div>
      {showCorrect && (
        <div role="listitem" className="option practice-correct"
          style={{ cursor: 'default' }}
          aria-label={t('result.correctAnswer')}>
          <span className="key" aria-hidden="true">
            <Icon name="check" size={15} />
          </span>
          <span className="u-grow num">
            {t('result.correctNumeric', {
              value: `${correctValue}${unit ? ` ${unit}` : ''}`,
            })}
            {tol && (
              <span className="u-text-2">
                {' · '}{t('passage.numericTolerance', { value: tol })}
              </span>
            )}
          </span>
          <Icon name="checkCircle" size={19} />
        </div>
      )}
      {right && (unit || tol) && (
        <p className="u-small u-text-2">
          {unit && t('passage.numericUnit', { unit })}
          {unit && tol ? ' · ' : ''}
          {tol && t('passage.numericTolerance', { value: tol })}
        </p>
      )}
    </div>
  );
}
