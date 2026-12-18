'use client';
import { useRouter } from 'next/navigation';
import React, { useEffect, useState } from 'react';
import Card from '@/components/ui/Card';
import { PlatformLogo } from '@/components/ui/PlatformLogo';
import Button from '@/components/ui/Button';
import Input from '@/components/ui/Input';
import { 
  Search, 
  Plus, 
  MoreVertical,
  Layers,
  Image as ImageIcon,
  Tag,
  Box,
  RefreshCw,
  Edit2,
  Trash2,
  ArrowUp,
  ArrowDown,
  ArrowUpDown,
  Send,
  Ban,
  Inbox
} from 'lucide-react';
import ChannelPushModal from '@/components/products/ChannelPushModal';
import { cn } from '@/lib/utils';
import { Money } from '@/components/ui/Money';
import api from '@/lib/api';

import Modal from '@/components/ui/Modal';
import { useToast } from '@/components/ui/Toast';
import { useStores } from '@/components/providers/StoresProvider';
import ConnectPrompt from '@/components/ui/ConnectPrompt';
import { useI18n, useT } from '@/i18n';

const PER_PAGE = 50;

type ProductFilter = 'out_of_stock' | 'low_stock' | 'no_price' | 'no_sku' | 'unlinked';

type SortKey = 'sku' | 'name' | 'price' | 'stock';

type ProductSummary = {
  total: number;
  out_of_stock: number;
  low_stock: number;
  no_price: number;
  no_sku: number;
  unlinked: number;
  low_stock_below: number;
  stock_value: { value: number; priced_units: number; unpriced_units: number } | null;
};

export default function ProductsPage() {
  const t = useT();
  const { locale } = useI18n();
  // Products the stores have and Hubby does not, waiting for a decision.
  const [fromStores, setFromStores] = useState(0);
  const router = useRouter();
  const { toast } = useToast();
  const { hasConnectedStore, stores } = useStores();
  const channels = stores.filter((s: any) => !s.is_master && s.platform !== 'odoo');
  const [pushAction, setPushAction] = useState<'add' | 'remove' | null>(null);
  const [products, setProducts] = useState<any[]>([]);
  const [isLoading, setIsLoading] = useState(true);
  const [search, setSearch] = useState('');
  const [isSyncing, setIsSyncing] = useState(false);
  const [deleteId, setDeleteId] = useState<number | null>(null);
  const [selectedIds, setSelectedIds] = useState<number[]>([]);
  const [categories, setCategories] = useState<any[]>([]);
  const [isCategoryModalOpen, setIsCategoryModalOpen] = useState(false);
  const [newCategoryName, setNewCategoryName] = useState('');
  const [isCreatingCategory, setIsCreatingCategory] = useState(false);
  const [filter, setFilter] = useState<ProductFilter | null>(null);
  const [page, setPage] = useState(1);
  const [paging, setPaging] = useState<{ from: number | null; to: number | null; total: number; last_page: number }>({ from: null, to: null, total: 0, last_page: 1 });
  const [summary, setSummary] = useState<ProductSummary | null>(null);
  const [sort, setSort] = useState<{ key: SortKey; direction: 'asc' | 'desc' } | null>(null);

  // First click sorts high to low (A to Z for text), the second flips it, the third clears.
  const toggleSort = (key: SortKey) => {
    const first = key === 'price' || key === 'stock' ? 'desc' : 'asc';
    if (sort?.key !== key) setSort({ key, direction: first });
    else if (sort.direction === first) setSort({ key, direction: first === 'desc' ? 'asc' : 'desc' });
    else setSort(null);
  };

  const sortHeader = (key: SortKey, label: string, align: 'start' | 'end') => (
    <th className="px-3 py-4" aria-sort={sort?.key === key ? (sort.direction === 'asc' ? 'ascending' : 'descending') : 'none'}>
      <button
        type="button"
        onClick={() => toggleSort(key)}
        className={cn('flex w-full items-center gap-1 whitespace-nowrap transition-colors hover:text-foreground', align === 'end' ? 'justify-end' : 'justify-start', sort?.key === key && 'text-foreground')}
      >
        {label}
        {sort?.key !== key ? <ArrowUpDown size={12} className="opacity-40" /> : sort.direction === 'asc' ? <ArrowUp size={12} /> : <ArrowDown size={12} />}
      </button>
    </th>
  );

  const fetchSummary = async () => {
    try {
      const res = await api.get('/products/summary');
      setSummary(res.data);
    } catch (err) {
      console.error('Failed to fetch product summary', err);
    }
  };

  const fetchProducts = async () => {
    setIsLoading(true);
    try {
      const params: any = { per_page: PER_PAGE, page };
      if (search) params.search = search;
      if (filter) params.filter = filter;
      if (sort) { params.sort = sort.key; params.direction = sort.direction; }

      const [productsRes, categoriesRes] = await Promise.all([
        api.get('/products', { params }),
        api.get('/categories')
      ]);
      const { data, from, to, total, last_page } = productsRes.data;
      setProducts(data);
      setPaging({ from, to, total, last_page });
      setCategories(categoriesRes.data);
    } catch (err) {
      console.error('Failed to fetch data', err);
    } finally {
      setIsLoading(false);
    }
  };

  const handleSync = async () => {
    if (!hasConnectedStore) {
      toast(t('products.list.toastConnectFirst'), 'info');
      return;
    }
    setIsSyncing(true);
    try {
      // Pass selected ids when any are checked (otherwise syncs all).
      await api.post('/products/sync', selectedIds.length ? { product_ids: selectedIds } : {});
      toast(t('products.list.toastSyncStarted'), 'success');
    } catch (err) {
      console.error('Sync failed', err);
      toast(t('products.list.toastSyncFailed'), 'error');
    } finally {
      setIsSyncing(false);
    }
  };

  const handleDelete = async () => {
    if (!deleteId) return;
    try {
      await api.delete(`/products/${deleteId}`);
      setProducts(products.filter(p => p.id !== deleteId));
      setSelectedIds(selectedIds.filter(id => id !== deleteId));
      setDeleteId(null);
      fetchSummary();
    } catch (err) {
      console.error('Delete failed', err);
      toast(t('products.list.toastDeleteFailed'), 'error');
    }
  };

  const handleBulkDelete = async () => {
    if (!confirm(`${t('products.list.bulkDeleteConfirmPrefix')} ${selectedIds.length} ${t('products.list.bulkDeleteConfirmSuffix')}`)) return;
    try {
      // For now, we delete one by one if backend doesn't support bulk delete
      await Promise.all(selectedIds.map(id => api.delete(`/products/${id}`)));
      setProducts(products.filter(p => !selectedIds.includes(p.id)));
      setSelectedIds([]);
      fetchSummary();
      toast(t('products.list.toastBulkDeleted'), 'success');
    } catch (err) {
      console.error('Bulk delete failed', err);
      toast(t('products.list.toastBulkDeleteFailed'), 'error');
    }
  };

  const toggleSelectAll = () => {
    if (selectedIds.length === products.length) {
      setSelectedIds([]);
    } else {
      setSelectedIds(products.map(p => p.id));
    }
  };

  const toggleSelect = (id: number) => {
    if (selectedIds.includes(id)) {
      setSelectedIds(selectedIds.filter(sid => sid !== id));
    } else {
      setSelectedIds([...selectedIds, id]);
    }
  };

  const handleCreateCategory = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!newCategoryName) return;
    setIsCreatingCategory(true);
    try {
      const response = await api.post('/categories', { name: newCategoryName });
      setCategories([...categories, response.data]);
      setNewCategoryName('');
    } catch (err) {
      console.error('Failed to create category', err);
    } finally {
      setIsCreatingCategory(false);
    }
  };

  const handleDeleteCategory = async (id: number) => {
    try {
      await api.delete(`/categories/${id}`);
      setCategories(categories.filter(c => c.id !== id));
    } catch (err) {
      console.error('Failed to delete category', err);
    }
  };

  // A new search or filter starts again from the first page.
  useEffect(() => { setPage(1); }, [search, filter, sort]);

  useEffect(() => {
    const timer = setTimeout(() => {
      fetchProducts();
    }, 300);
    return () => clearTimeout(timer);
  }, [search, filter, page, sort]);

  useEffect(() => { fetchSummary(); }, []);
  useEffect(() => {
    api.get('/channel-listings', { params: { per_page: 10 } })
      .then((res) => setFromStores(Number(res.data?.counts?.new ?? 0)))
      .catch(() => {});
  }, []);

  const cards: { key: ProductFilter | null; label: string; value: number | undefined; hint?: string; tone?: string }[] = [
    { key: null, label: t('products.list.cardTotal'), value: summary?.total },
    { key: 'out_of_stock', label: t('products.list.cardOutOfStock'), value: summary?.out_of_stock, tone: 'text-negative' },
    { key: 'low_stock', label: t('products.list.cardLowStock'), value: summary?.low_stock, hint: summary ? `${t('products.list.cardLowStockHint')} ${summary.low_stock_below}` : undefined, tone: 'text-warning' },
    { key: 'no_price', label: t('products.list.cardNoPrice'), value: summary?.no_price, tone: 'text-negative' },
    { key: 'no_sku', label: t('products.list.cardNoSku'), value: summary?.no_sku, tone: 'text-warning' },
    { key: 'unlinked', label: t('products.list.cardUnlinked'), value: summary?.unlinked, tone: 'text-warning' },
  ];

  return (
    <div className="space-y-6">
      <div className="flex flex-col md:flex-row md:items-center justify-between gap-4">
        <div>
          <h1 className="text-[28px] leading-tight font-black tracking-[-0.025em]">{t('products.list.title')}</h1>
          <p className="text-muted-foreground text-sm">{t('products.list.subtitle')}</p>
        </div>
        <div className="flex items-center gap-3">
          {fromStores > 0 && (
            <Button variant="outline" size="sm" onClick={() => router.push('/products/from-stores')}>
              <Inbox size={16} className="me-2" />
              {locale === 'ar' ? `جديد من المتاجر (${fromStores})` : `New from stores (${fromStores})`}
            </Button>
          )}
          <Button 
            variant="outline" 
            size="sm" 
            onClick={handleSync}
            isLoading={isSyncing}
          >
            <RefreshCw size={16} className={cn("me-2", isSyncing && "animate-spin")} />
            {t('products.list.syncProducts')}
          </Button>
          <Button 
            variant="primary" 
            size="sm"
            onClick={() => router.push('/products/new')}
          >
            <Plus size={16} className="me-2" />
            {t('products.list.addGlobalProduct')}
          </Button>
        </div>
      </div>

      <div className="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-7">
        {cards.map((card) => {
          const active = filter === card.key;
          return (
            <button
              key={card.key ?? 'all'}
              type="button"
              aria-pressed={active}
              onClick={() => setFilter(card.key === filter ? null : card.key)}
              className={cn(
                'rounded-2xl border bg-card p-4 text-start transition-colors hover:border-primary/50',
                active ? 'border-primary ring-1 ring-primary' : 'border-border'
              )}
            >
              <p className={cn('text-[26px] font-black leading-none tracking-[-0.03em] tabular-nums', card.value ? card.tone : undefined)}>
                {card.value === undefined ? '—' : card.value.toLocaleString('en-US')}
              </p>
              <p className="mt-1.5 text-xs text-muted-foreground">
                {card.label}{card.hint && <span className="opacity-70"> · {card.hint}</span>}
              </p>
            </button>
          );
        })}
        {summary?.stock_value && (
          <div className="rounded-2xl border border-border bg-card p-4">
            <p className="truncate text-[22px] font-black leading-none tracking-[-0.03em] tabular-nums"><Money amount={summary.stock_value.value} /></p>
            <p className="mt-1.5 text-xs text-muted-foreground">{t('products.list.cardStockValue')}</p>
            {summary.stock_value.unpriced_units > 0 && (
              <p className="mt-1 text-[11px] text-warning">{summary.stock_value.unpriced_units.toLocaleString('en-US')} {t('products.list.cardStockValueMissing')}</p>
            )}
          </div>
        )}
      </div>

      <div className="flex flex-col md:flex-row gap-4 items-center justify-between">
        <div className="relative w-full md:w-96">
          <Search className="absolute start-3 top-1/2 -translate-y-1/2 text-muted-foreground" size={18} />
          <Input
            placeholder={t('products.list.searchPlaceholder')}
            className="ps-10"
            value={search}
            onChange={(e) => setSearch(e.target.value)}
          />
        </div>
        <div className="flex items-center gap-2">
          <Button variant="ghost" size="sm" className="text-xs" onClick={() => {router.push('/categories')}}>
            <Tag size={14} className="me-2" />
            {t('products.list.categories')} ({categories.length})
          </Button>
          <div className="relative group">
            <Button variant="ghost" size="sm" className={cn("text-xs", selectedIds.length > 0 && "bg-primary/10 text-primary")}>
              <Layers size={14} className="me-2" />
              {selectedIds.length > 0 ? `${selectedIds.length} ${t('products.list.selectedSuffix')}` : t('products.list.bulkActions')}
            </Button>
            {selectedIds.length > 0 && (
              <div className="absolute top-full end-0 mt-2 w-48 bg-card border border-border rounded-xl shadow-xl z-20 overflow-hidden">
                <button 
                  onClick={handleSync}
                  className="w-full px-4 py-3 text-xs text-start hover:bg-accent flex items-center gap-2"
                >
                  <RefreshCw size={12} /> {t('products.list.syncSelected')}
                </button>
                {channels.length > 0 && (
                  <>
                    <button
                      onClick={() => setPushAction('add')}
                      className="w-full px-4 py-3 text-xs text-start hover:bg-accent flex items-center gap-2"
                    >
                      <Send size={12} /> {t('products.list.sendToChannel')}
                    </button>
                    <button
                      onClick={() => setPushAction('remove')}
                      className="w-full px-4 py-3 text-xs text-start hover:bg-accent flex items-center gap-2"
                    >
                      <Ban size={12} /> {t('products.list.stopSendingToChannel')}
                    </button>
                  </>
                )}
                <button 
                  onClick={handleBulkDelete}
                  className="w-full px-4 py-3 text-xs text-start hover:bg-destructive/10 text-destructive flex items-center gap-2"
                >
                  <Trash2 size={12} /> {t('products.list.deleteSelected')}
                </button>
                <button 
                  onClick={() => setSelectedIds([])}
                  className="w-full px-4 py-3 text-xs text-start border-t border-border hover:bg-accent"
                >
                  {t('products.list.clearSelection')}
                </button>
              </div>
            )}
          </div>
        </div>
      </div>

      {selectedIds.length > 0 && (
        <div className="bg-primary/10 border border-primary/20 p-3 rounded-xl flex items-center justify-between">
          <p className="text-xs font-bold text-primary">{selectedIds.length} {t('products.list.selectedForBulk')}</p>
          <div className="flex items-center gap-2">
            <Button size="xs" variant="outline" onClick={toggleSelectAll}>
              {selectedIds.length === products.length ? t('products.list.deselectAll') : t('products.list.selectAll')}
            </Button>
            <Button size="xs" variant="primary" onClick={handleBulkDelete}>{t('products.list.deleteAll')}</Button>
          </div>
        </div>
      )}

      {!isLoading && !hasConnectedStore && products.length === 0 ? (
        <ConnectPrompt description={t('products.list.connectPromptDesc')} />
      ) : (
      <Card className="p-0 overflow-hidden">
        {isLoading ? (
          <div className="py-20 text-center">
            <div className="animate-spin rounded-full h-8 w-8 border-b-2 border-primary mx-auto mb-4"></div>
            <p className="text-muted-foreground">{t('products.list.loading')}</p>
          </div>
        ) : (
          <div className="overflow-x-auto">
            <table className="w-full text-start text-sm">
              <thead>
                <tr className="border-b border-border text-xs font-bold text-muted-foreground">
                  <th className="w-12 ps-5 py-4" />
                  {sortHeader('sku', 'SKU', 'start')}
                  {sortHeader('name', t('nav.products'), 'start')}
                  {sortHeader('price', t('products.list.price'), 'end')}
                  {sortHeader('stock', t('products.list.stock'), 'end')}
                  <th className="px-3 py-4"><span className="block whitespace-nowrap text-start">{t('products.list.connectedStores')}</span></th>
                  <th className="w-24 pe-5 py-4" />
                </tr>
              </thead>
              <tbody className="divide-y divide-border">
                {products.map((product) => (
                  <tr
                    key={product.id}
                    onClick={() => router.push(`/products/${product.id}`)}
                    className="group cursor-pointer transition-colors hover:bg-accent/40"
                  >
                    <td className="ps-5 py-3" onClick={(e) => { e.stopPropagation(); toggleSelect(product.id); }}>
                      <div className={cn(
                        "w-5 h-5 rounded border-2 flex items-center justify-center transition-all",
                        selectedIds.includes(product.id) ? "bg-primary border-primary" : "bg-card border-muted-foreground/40"
                      )}>
                        {selectedIds.includes(product.id) && <Plus size={12} className="text-primary-foreground rotate-45" />}
                      </div>
                    </td>
                    <td className="px-3 py-3 font-mono text-xs text-muted-foreground whitespace-nowrap">{product.sku || '—'}</td>
                    <td className="px-3 py-3">
                      <div className="flex items-center gap-3 min-w-0">
                        <span className="flex h-11 w-11 shrink-0 items-center justify-center overflow-hidden rounded-xl bg-muted text-xs font-bold text-muted-foreground">
                          {product.image_url
                            ? <img src={product.image_url} alt="" className="h-full w-full object-cover" />
                            : <ImageIcon size={18} />}
                        </span>
                        <span className="line-clamp-2 min-w-0 font-bold">{product.name}</span>
                      </div>
                    </td>
                    <td className="px-3 py-3 font-bold tabular-nums"><span className="flex justify-end whitespace-nowrap"><Money amount={product.price} /></span></td>
                    <td className="px-3 py-3">
                      <span className="flex justify-end">
                        {product.stock <= 0 ? (
                          <span className="whitespace-nowrap rounded-full bg-negative/15 px-2.5 py-1 text-xs font-bold text-negative">{t('products.list.outOfStock')}</span>
                        ) : (
                          <span className={cn("font-bold tabular-nums", product.stock <= 15 ? "text-warning" : "text-foreground")}>{product.stock}</span>
                        )}
                      </span>
                    </td>
                    <td className="px-3 py-3">
                      <div className="flex flex-wrap items-center gap-1.5">
                        {product.stores?.map((store: any, i: number) => (
                          <span key={i} title={store.name}><PlatformLogo platform={store.platform} size={18} /></span>
                        ))}
                        {!product.stores?.length && <span className="text-xs text-muted-foreground">—</span>}
                      </div>
                    </td>
                    <td className="pe-5 py-3">
                      <div className="flex items-center justify-end gap-1">
                        <button
                          aria-label="Edit"
                          className="rounded-lg p-2 text-muted-foreground transition-colors hover:bg-accent hover:text-foreground"
                          onClick={(e) => { e.stopPropagation(); router.push(`/products/${product.id}/edit`); }}
                        >
                          <Edit2 size={16} />
                        </button>
                        <button
                          aria-label="Delete"
                          className="rounded-lg p-2 text-muted-foreground transition-colors hover:bg-destructive/10 hover:text-destructive"
                          onClick={(e) => { e.stopPropagation(); setDeleteId(product.id); }}
                        >
                          <Trash2 size={16} />
                        </button>
                      </div>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
            {!products.length && (filter || search) && (
              <div className="flex flex-col items-center gap-3 py-16 text-sm text-muted-foreground">
                <span>{t('products.list.noMatches')}</span>
                {filter && <Button size="xs" variant="outline" onClick={() => setFilter(null)}>{t('products.list.clearFilter')}</Button>}
              </div>
            )}
            {!products.length && !filter && !search && (
              <button
                onClick={() => router.push('/products/new')}
                className="flex w-full flex-col items-center gap-3 py-16 text-muted-foreground transition-colors hover:text-primary"
              >
                <Plus size={24} />
                <span className="text-sm font-medium">{t('products.list.addNewProduct')}</span>
              </button>
            )}
            {paging.total > 0 && (
              <div className="flex flex-wrap items-center justify-between gap-3 border-t border-border px-5 py-3 text-xs text-muted-foreground">
                <span className="tabular-nums">
                  {t('products.list.showing')} {paging.from?.toLocaleString('en-US')}–{paging.to?.toLocaleString('en-US')} {t('products.list.of')} {paging.total.toLocaleString('en-US')}
                </span>
                {paging.last_page > 1 && (
                  <div className="flex items-center gap-2">
                    <Button size="xs" variant="outline" disabled={page <= 1} onClick={() => setPage(page - 1)}>{t('products.list.previous')}</Button>
                    <span className="tabular-nums">{page} / {paging.last_page}</span>
                    <Button size="xs" variant="outline" disabled={page >= paging.last_page} onClick={() => setPage(page + 1)}>{t('products.list.next')}</Button>
                  </div>
                )}
              </div>
            )}
          </div>
        )}
      </Card>
      )}
      <Modal
        isOpen={isCategoryModalOpen}
        onClose={() => setIsCategoryModalOpen(false)}
        title={t('products.list.manageCategories')}
      >
        <div className="space-y-6">
          <form onSubmit={handleCreateCategory} className="flex gap-2">
            <Input
              placeholder={t('products.list.categoryNamePlaceholder')}
              value={newCategoryName}
              onChange={(e) => setNewCategoryName(e.target.value)}
              className="flex-1"
            />
            <Button type="submit" isLoading={isCreatingCategory}>{t('products.list.add')}</Button>
          </form>

          <div className="space-y-2">
            {categories.map((category) => (
              <div key={category.id} className="flex items-center justify-between p-3 rounded-xl bg-accent/20 border border-border">
                <div className="flex items-center gap-3">
                  <Tag size={14} className="text-primary" />
                  <span className="text-sm font-medium">{category.name}</span>
                </div>
                <button 
                  onClick={() => handleDeleteCategory(category.id)}
                  className="p-1.5 text-muted-foreground hover:text-destructive hover:bg-destructive/10 rounded-lg transition-all"
                >
                  <Trash2 size={14} />
                </button>
              </div>
            ))}
            {categories.length === 0 && (
              <p className="text-center py-6 text-sm text-muted-foreground">{t('products.list.noCategories')}</p>
            )}
          </div>
          
          <div className="flex justify-end pt-4 border-t border-border">
            <Button variant="outline" onClick={() => setIsCategoryModalOpen(false)}>{t('products.list.done')}</Button>
          </div>
        </div>
      </Modal>

      {pushAction && (
        <ChannelPushModal
          action={pushAction}
          productIds={selectedIds}
          channels={channels}
          onClose={() => setPushAction(null)}
        />
      )}

      <Modal 
        isOpen={!!deleteId} 
        onClose={() => setDeleteId(null)}
        title={t('products.list.deleteProductTitle')}
      >
        <div className="space-y-4">
          <p className="text-sm text-muted-foreground">
            {t('products.list.deleteProductBody')}
          </p>
          <div className="flex justify-end gap-3">
            <Button variant="outline" onClick={() => setDeleteId(null)}>{t('products.list.cancel')}</Button>
            <Button variant="destructive" onClick={handleDelete}>{t('products.list.deleteProductButton')}</Button>
          </div>
        </div>
      </Modal>
    </div>
  );
}

