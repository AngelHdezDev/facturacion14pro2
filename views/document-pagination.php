<div class="pagination document-pagination">
    <div class="document-pagination-details">
        <span>Mostrando <strong data-document-shown><?= number_format($pagination['shown']) ?></strong>
            de <strong data-document-total="<?= $pagination['total'] ?>"><?= number_format($pagination['total']) ?></strong>
            <?= e($pagination['label']) ?></span>
        <label>Por página
            <select name="per_page" form="<?= e($pagination['form']) ?>" data-document-page-size aria-label="<?= e(ucfirst($pagination['label']) . ' por página') ?>">
                <?php foreach ($documentPageSizes as $pageSizeOption): ?>
                    <option value="<?= $pageSizeOption ?>"<?= $pageSizeOption === $documentPerPage ? ' selected' : '' ?>><?= $pageSizeOption ?></option>
                <?php endforeach; ?>
            </select>
        </label>
    </div>
    <nav class="pagination-pages" aria-label="<?= e('Paginación de ' . $pagination['label']) ?>">
        <?php if ($pagination['page'] > 1): ?>
            <a class="button compact" href="?<?= e(http_build_query($pagination['filters'] + ['page' => $pagination['page'] - 1])) ?>">Anterior</a>
        <?php else: ?>
            <button class="button compact" type="button" disabled>Anterior</button>
        <?php endif; ?>
        <span class="operation-badge document-pagination-current" aria-current="page"
              data-document-current-page="<?= $pagination['page'] ?>"><?= $pagination['page'] ?> / <?= $pagination['lastPage'] ?></span>
        <?php if ($pagination['page'] < $pagination['lastPage']): ?>
            <a class="button compact" data-document-next href="?<?= e(http_build_query($pagination['filters'] + ['page' => $pagination['page'] + 1])) ?>">Siguiente</a>
        <?php else: ?>
            <button class="button compact" type="button" disabled>Siguiente</button>
        <?php endif; ?>
    </nav>
</div>
