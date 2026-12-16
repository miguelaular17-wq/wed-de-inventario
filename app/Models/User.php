<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    public const ROLE_ADMIN = 'admin';
    public const ROLE_SUPERVISOR = 'supervisor';
    public const ROLE_TELEFONIA = 'telefonia';
    public const ROLE_COMPRADOR = 'comprador';
    /** @deprecated Rol eliminado del catálogo; se mantiene por compatibilidad. */
    public const ROLE_SEDE = 'sede';
    public const ROLE_VENDEDOR = 'vendedor';
    public const ROLE_MARKETING = 'marketing';
    public const ROLE_FINANZAS = 'finanzas';
    public const ROLE_COBRANZA = 'cobranza';
    public const ROLE_CONTABILIDAD = 'contabilidad';
    public const ROLE_AUDITOR = 'auditor';
    public const ROLE_TESORERIA = 'tesoreria';
    public const ROLE_GERENTE = 'gerente';
    public const ROLE_RRHH = 'rrhh';
    public const ROLE_TECNICO = 'tecnico';
    public const ROLE_AVANCES = 'avances';
    public const ROLE_MAYOR = 'mayor';

    /**
     * Etiquetas de rol en UI (código => nombre).
     * El rol "sede" se eliminó del catálogo.
     *
     * @var array<string, string>
     */
    public const ROLE_LABELS = [
        self::ROLE_ADMIN => 'Admin',
        self::ROLE_GERENTE => 'Gerente',
        self::ROLE_SUPERVISOR => 'Supervisor de tienda',
        self::ROLE_TELEFONIA => 'Asesor de venta telefonía',
        self::ROLE_VENDEDOR => 'Call center',
        self::ROLE_COMPRADOR => 'Comprador',
        self::ROLE_MARKETING => 'Marketing',
        self::ROLE_FINANZAS => 'Finanzas',
        self::ROLE_COBRANZA => 'Cobranza',
        self::ROLE_CONTABILIDAD => 'Contabilidad',
        self::ROLE_AUDITOR => 'Auditor',
        self::ROLE_TESORERIA => 'Tesorería',
        self::ROLE_RRHH => 'RRHH',
        self::ROLE_TECNICO => 'Técnico',
        self::ROLE_AVANCES => 'Avances',
        self::ROLE_MAYOR => 'Mayor',
    ];

    /**
     * Cargo de nómina que corresponde a cada rol de usuario.
     * vendedor/Call center: en JRZ la excepción operativa son receptores de mercancía.
     *
     * @var array<string, int>
     */
    public const ROLE_CARGO_IDS = [
        self::ROLE_ADMIN => 44, // DESARROLLADOR DE SISTEMA
        self::ROLE_GERENTE => 19, // Gerente
        self::ROLE_SUPERVISOR => 1, // Supervisor de tienda
        self::ROLE_TELEFONIA => 28, // Asesor de venta telefonía
        self::ROLE_VENDEDOR => 7, // Call center
        self::ROLE_COMPRADOR => 40, // ANALISTA DE COMPRAS
        self::ROLE_MARKETING => 8, // Marketing
        self::ROLE_FINANZAS => 37, // Finanzas
        self::ROLE_COBRANZA => 38, // Analista de Cuentas por Cobrar
        self::ROLE_CONTABILIDAD => 14, // Contador
        self::ROLE_TESORERIA => 15, // Analista de Tesoreria
        self::ROLE_RRHH => 25, // Coordinadora de RRHH
        self::ROLE_TECNICO => 29, // Servicio técnico
    ];

    public static function etiquetaRol(?string $role): string
    {
        $role = (string) $role;
        if ($role === self::ROLE_SEDE) {
            return 'Sede (eliminado)';
        }

        return self::ROLE_LABELS[$role] ?? ucfirst($role);
    }

    /**
     * Roles seleccionables al crear/editar usuarios (sin "sede").
     *
     * @return array<string, string>
     */
    public static function rolesSeleccionables(): array
    {
        return self::ROLE_LABELS;
    }

    public static function cargoIdParaRol(?string $role): ?int
    {
        $role = (string) $role;

        return self::ROLE_CARGO_IDS[$role] ?? null;
    }

    public const COBRANZA_CLIENTES_TODOS = 'todos';
    public const COBRANZA_CLIENTES_REGULARES = 'regulares';
    public const COBRANZA_CLIENTES_PERSONALES = 'personales';

    public const COBRANZA_CLIENTES_OPCIONES = [
        self::COBRANZA_CLIENTES_TODOS => 'Todos',
        self::COBRANZA_CLIENTES_REGULARES => 'Solo Regulares',
        self::COBRANZA_CLIENTES_PERSONALES => 'Solo Personales',
    ];

    /** Roles de oficina que no eligen ni usan sede de operación. */
    public const ROLES_WITHOUT_SEDE = [
        self::ROLE_COMPRADOR,
        self::ROLE_MARKETING,
        self::ROLE_FINANZAS,
        self::ROLE_COBRANZA,
        self::ROLE_CONTABILIDAD,
        self::ROLE_AUDITOR,
        self::ROLE_TESORERIA,
        self::ROLE_GERENTE,
        self::ROLE_RRHH,
        self::ROLE_AVANCES,
        self::ROLE_MAYOR,
    ];

    /** Roles con sede fija asignada; solo cambian de sede de operación con el permiso sede.cambiar. */
    public const ROLES_SEDE_LOCKED = [
        self::ROLE_SUPERVISOR,
        self::ROLE_TELEFONIA,
        self::ROLE_TECNICO,
    ];

    /** @var list<string>|null */
    protected ?array $extraPermissionCache = null;

    protected $fillable = [
        'name',
        'email',
        'password',
        'password_plain',
        'role',
        'sede',
        'tutorial_step',
        'ver_publicidad_equipo',
        'cobranza_clientes',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'ver_publicidad_equipo' => 'boolean',
        ];
    }

    public function alcanceCobranzaClientes(): string
    {
        if ($this->isAdmin()) {
            return self::COBRANZA_CLIENTES_TODOS;
        }

        $valor = strtolower(trim((string) ($this->cobranza_clientes ?: self::COBRANZA_CLIENTES_TODOS)));

        return array_key_exists($valor, self::COBRANZA_CLIENTES_OPCIONES)
            ? $valor
            : self::COBRANZA_CLIENTES_TODOS;
    }

    public function puedeCambiarTipoClienteCobranza(): bool
    {
        return $this->isAdmin() || $this->alcanceCobranzaClientes() === self::COBRANZA_CLIENTES_TODOS;
    }

    public static function normalizarCobranzaClientes(?string $valor): string
    {
        $valor = strtolower(trim((string) $valor));

        return array_key_exists($valor, self::COBRANZA_CLIENTES_OPCIONES)
            ? $valor
            : self::COBRANZA_CLIENTES_TODOS;
    }

    public function isAdmin(): bool
    {
        return $this->role === self::ROLE_ADMIN || $this->role === self::ROLE_GERENTE;
    }

    public function isSupervisor(): bool
    {
        return $this->role === self::ROLE_SUPERVISOR;
    }

    public function isTelefonia(): bool
    {
        return $this->role === self::ROLE_TELEFONIA;
    }

    public function isComprador(): bool
    {
        return $this->role === self::ROLE_COMPRADOR;
    }

    /** @return list<string> */
    public function proveedoresAsignados(): array
    {
        if (! $this->isComprador()) {
            return [];
        }

        return ProveedorComprador::proveedoresDeUsuario((int) $this->id);
    }

    public function isSede(): bool
    {
        return $this->role === self::ROLE_SEDE;
    }

    public function isVendedor(): bool
    {
        return $this->role === self::ROLE_VENDEDOR;
    }

    public function isMarketing(): bool
    {
        return $this->role === self::ROLE_MARKETING;
    }

    public function isAuditor(): bool
    {
        return $this->role === self::ROLE_AUDITOR;
    }

    public function isTesoreria(): bool
    {
        return $this->role === self::ROLE_TESORERIA;
    }

    public function isFinanzas(): bool
    {
        return $this->role === self::ROLE_FINANZAS;
    }

    public function isCobranza(): bool
    {
        return $this->role === self::ROLE_COBRANZA;
    }

    public function isContabilidad(): bool
    {
        return $this->role === self::ROLE_CONTABILIDAD;
    }

    public function isGerente(): bool
    {
        return $this->role === self::ROLE_GERENTE;
    }

    public function isRrhh(): bool
    {
        return $this->role === self::ROLE_RRHH;
    }

    public function isTecnico(): bool
    {
        return $this->role === self::ROLE_TECNICO;
    }

    public function isAvances(): bool
    {
        return $this->role === self::ROLE_AVANCES;
    }

    public function isMayor(): bool
    {
        return $this->role === self::ROLE_MAYOR;
    }

    /** Flujo de Caja reducido a «Otros egresos (avances y cambios)»: tiene el permiso de avances y no el de finanzas. */
    public function soloAvances(): bool
    {
        return $this->canAccess('finanzas.avances') && ! $this->canAccess('finanzas.ver');
    }

    /**
     * Ficha de nómina de servicio técnico enlazada a este usuario.
     */
    public function empleadoServicioTecnico(): ?\App\Models\Nomina\NominaEmpleado
    {
        try {
            if (! \Illuminate\Support\Facades\Schema::hasTable('nomina_empleados')) {
                return null;
            }

            return \App\Models\Nomina\NominaEmpleado::query()
                ->where('user_id', $this->id)
                ->where('es_servicio_tecnico', true)
                ->where('estado', 'ACTIVO')
                ->first();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Técnico (rol o ficha ST enlazada): solo ve sus facturas de taller.
     * Gerente y admin ven todas.
     */
    public function veSoloSusFacturasTaller(): bool
    {
        if ($this->veTodoServicio()) {
            return false;
        }

        return $this->isTecnico() || $this->empleadoServicioTecnico() !== null;
    }

    public function sedeIsLocked(): bool
    {
        return $this->tieneSedeFija() && ! $this->canAccess('sede.cambiar');
    }

    /** Su sede asignada la cambia solo un administrador, aunque tenga permiso de operar en otra. */
    public function tieneSedeFija(): bool
    {
        return in_array($this->role, self::ROLES_SEDE_LOCKED, true);
    }

    public function scopesServicioToOwnSede(): bool
    {
        return $this->isTecnico() && ! $this->veTodoServicio();
    }

    /** Sus órdenes de servicio técnico nacen siempre en su sede: no elige otra sede de origen. */
    public function creaServicioEnSuSede(): bool
    {
        return trim((string) $this->sede) !== ''
            && ($this->tieneSedeFija() || $this->isVendedor())
            && ! $this->veTodoServicio();
    }

    /** Servicio técnico completo, como el gerente: todas las sedes, órdenes, facturas y transferencias. */
    public function veTodoServicio(): bool
    {
        return $this->isAdmin() || $this->isGerente() || $this->canAccess('servicio.todo');
    }

    public function puedeTransferirServicio(): bool
    {
        if ($this->veTodoServicio()) {
            return true;
        }

        if ($this->canAccess('servicio.transferir')) {
            return true;
        }

        // Supervisores u otros con acceso ST completo (no técnico acotado a su sede).
        return $this->canAccess('servicio') && ! $this->scopesServicioToOwnSede();
    }

    /**
     * Tablas de Compras que se pueden asignar aparte del permiso completo.
     *
     * @return array<string, string> tab => permission
     */
    public static function comprasTabPermissions(): array
    {
        return [
            'distribucion' => 'compras.distribucion',
            'necesidad' => 'compras.necesidad',
            'proveedores' => 'compras.proveedores',
            'sobrestock' => 'compras.sobrestock',
            'qpedir' => 'compras.qpedir',
            'existencias' => 'compras.existencias',
            'publicidad' => 'compras.publicidad',
        ];
    }

    public function hasFullComprasAccess(): bool
    {
        return $this->canAccess('compras');
    }

    public function canEnterCompras(): bool
    {
        if ($this->hasFullComprasAccess()) {
            return true;
        }

        foreach (self::comprasTabPermissions() as $permission) {
            if ($this->canAccess($permission)) {
                return true;
            }
        }

        return false;
    }

    public function canAccessComprasTab(string $tab): bool
    {
        $permiso = self::comprasTabPermissions()[$tab] ?? null;
        if ($permiso && app(\App\Services\AccesosService::class)->permisoBloqueado($this, $permiso)) {
            return false;
        }

        if ($this->hasFullComprasAccess()) {
            return true;
        }

        if ($tab === 'publicidad' && $this->isMarketing()) {
            return true;
        }

        $permission = self::comprasTabPermissions()[$tab] ?? null;

        return $permission ? $this->canAccess($permission) : false;
    }

    /**
     * Query string del primer tab de compras permitido (dashboard).
     *
     * @return array<string, string>
     */
    public function defaultComprasRouteParams(): array
    {
        if ($this->canAccessComprasTab('distribucion')) {
            return ['tab' => 'productos'];
        }
        if ($this->canAccessComprasTab('necesidad')) {
            return ['tab' => 'productos', 'status' => 'Comprar'];
        }
        if ($this->canAccessComprasTab('proveedores')) {
            return ['tab' => 'proveedores'];
        }
        if ($this->canAccessComprasTab('sobrestock')) {
            return ['tab' => 'sobrestock'];
        }
        if ($this->canAccessComprasTab('qpedir')) {
            return ['tab' => 'qpedir'];
        }
        if ($this->canAccessComprasTab('publicidad')) {
            return ['tab' => 'publicidad'];
        }

        return ['tab' => 'productos'];
    }

    public function defaultComprasUrl(): string
    {
        if (
            ! $this->hasFullComprasAccess()
            && $this->canAccessComprasTab('existencias')
            && ! $this->canAccessComprasTab('distribucion')
            && ! $this->canAccessComprasTab('necesidad')
            && ! $this->canAccessComprasTab('proveedores')
            && ! $this->canAccessComprasTab('sobrestock')
            && ! $this->canAccessComprasTab('qpedir')
            && ! $this->canAccessComprasTab('publicidad')
        ) {
            return route('comprador.existencias');
        }

        return route('comprador.dashboard', $this->defaultComprasRouteParams());
    }

    public function canSeeCatalogoExistencias(): bool
    {
        return $this->isVendedor()
            || $this->canAccess('catalogo.existencias')
            || $this->canSeeCatalogoPrecios();
    }

    public function canSeeCatalogoPrecios(): bool
    {
        return $this->isVendedor()
            || $this->isComprador()
            || $this->canAccess('catalogo.precios');
    }

    public function extraPermissions(): HasMany
    {
        return $this->hasMany(UserPermission::class);
    }

    /**
     * @return list<string>
     */
    public function extraPermissionKeys(): array
    {
        if ($this->extraPermissionCache !== null) {
            return $this->extraPermissionCache;
        }

        try {
            if ($this->relationLoaded('extraPermissions')) {
                return $this->extraPermissionCache = $this->extraPermissions->pluck('permission')->all();
            }

            return $this->extraPermissionCache = $this->extraPermissions()->pluck('permission')->all();
        } catch (\Throwable) {
            return $this->extraPermissionCache = [];
        }
    }

    /**
     * Permisos que vienen del rol (sin extras).
     *
     * @return list<string>
     */
    public function rolePermissionKeys(): array
    {
        $perms = config('permissions.roles.'.$this->role, []);
        if (in_array('*', $perms, true) || $this->isAdmin()) {
            return array_keys(config('permissions.assignable', []));
        }

        return array_values($perms);
    }

    public function canAccess(string $permission): bool
    {
        // Función negada por el administrador: pesa más que el rol, también para el gerente.
        if (app(\App\Services\AccesosService::class)->permisoBloqueado($this, $permission)) {
            return false;
        }

        if ($this->isAdmin()) {
            return true;
        }

        if ($permission === 'servicio' && $this->empleadoServicioTecnico() !== null) {
            return true;
        }

        $owned = array_merge($this->rolePermissionKeys(), $this->extraPermissionKeys());

        if ($permission === 'finanzas.ver' && in_array('finanzas.editar', $owned, true)) {
            return true;
        }

        if (in_array($permission, ['servicio', 'servicio.inventario', 'servicio.transferir'], true) && in_array('servicio.todo', $owned, true)) {
            return true;
        }

        if ($permission === 'nomina.periodos' && in_array('nomina', $owned, true)) {
            return true;
        }

        if ($permission === 'ventas_mayor' && in_array('ventas_mayor.catalogo', $owned, true)) {
            return true;
        }

        if ($permission === 'nomina.comisiones' && in_array('nomina', $owned, true)) {
            return true;
        }

        if ($permission === 'nomina.faltante_caja' && in_array('nomina', $owned, true)) {
            return true;
        }

        if ($permission === 'nomina.dias_libres' && in_array('nomina', $owned, true)) {
            return true;
        }

        if ($permission === 'nomina.deudas' && in_array('nomina', $owned, true)) {
            return true;
        }

        if ($permission === 'ventas.diarias' && in_array('tesoreria', $owned, true)) {
            return true;
        }

        if (in_array($permission, ['cuadre_caja', 'cuadre_caja.conciliar'], true) && in_array('tesoreria', $owned, true)) {
            return true;
        }

        if ($permission === 'cuadre_caja' && in_array('cuadre_caja.conciliar', $owned, true)) {
            return true;
        }

        if ($permission === 'incentivos' && in_array('gerencial', $owned, true)) {
            return true;
        }

        if (str_starts_with($permission, 'incentivos.') && array_intersect(['incentivos', 'gerencial'], $owned) !== []) {
            return true;
        }

        if ($permission === 'meta.ver' && in_array('meta', $owned, true)) {
            return true;
        }

        if ($permission === 'marketing.publicidad_equipo' && $this->isMarketing() && (bool) $this->ver_publicidad_equipo) {
            return true;
        }

        if ($permission === 'vendedor.jrz' && strtoupper(trim((string) $this->sede)) === 'JRZ') {
            return true;
        }

        // El personal de compras ve el catálogo JRZ (stock y ventas por sede) y su reporte por proveedor.
        if ($permission === 'vendedor.jrz' && ! $this->isMarketing()
            && ($this->role === self::ROLE_COMPRADOR || in_array('compras', $owned, true)
                || collect($owned)->contains(fn ($p) => str_starts_with((string) $p, 'compras.')))) {
            return true;
        }

        // Insumos: todos pueden pedir; despacho/catálogo solo gerente, call center JRZ o permiso explícito.
        if ($permission === 'insumos') {
            return true;
        }
        // Reporte «por comprar / no aplica»: quien despacha insumos y Compras (acceso completo) lo ven.
        if ($permission === 'insumos.reporte') {
            return in_array('insumos.reporte', $owned, true)
                || $this->canAccess('insumos.despachar')
                || ($this->hasFullComprasAccess() && ! $this->isMarketing());
        }
        if ($permission === 'insumos.despachar') {
            if (in_array('insumos.despachar', $owned, true)) {
                return true;
            }
            if ($this->isGerente()) {
                return true;
            }
            // Call center (rol vendedor) en sede JRZ.
            if ($this->role === self::ROLE_VENDEDOR && strtoupper(trim((string) $this->sede)) === 'JRZ') {
                return true;
            }
        }

        return in_array($permission, $owned, true);
    }

    /**
     * @param  list<string>  $permissions
     */
    public function canAccessAny(array $permissions): bool
    {
        foreach ($permissions as $permission) {
            if ($this->canAccess($permission)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $permissions
     */
    public function syncExtraPermissions(array $permissions): void
    {
        $assignable = array_keys(config('permissions.assignable', []));
        $requested = array_values(array_unique(array_intersect($permissions, $assignable)));
        $rolePerms = config('permissions.roles.'.$this->role, []);

        if (in_array('*', $rolePerms, true) || $this->isAdmin()) {
            $requested = [];
        } else {
            $requested = array_values(array_diff($requested, $rolePerms));
            if (in_array('finanzas.editar', $requested, true)) {
                $requested = array_values(array_diff($requested, ['finanzas.ver']));
            }
        }

        $this->extraPermissions()->delete();
        foreach ($requested as $permission) {
            $this->extraPermissions()->create(['permission' => $permission]);
        }

        $this->extraPermissionCache = $requested;
        $this->unsetRelation('extraPermissions');
    }

    public function canAccessNomina(): bool
    {
        return $this->canAccess('nomina');
    }

    /**
     * Menú y rutas de Reportes. Marketing tiene "compras" solo para Sobre Stock y Publicidad:
     * no ve reportes salvo que se le asigne el permiso "reportes" a ese usuario.
     */
    public function puedeVerReportes(): bool
    {
        if ($this->isMarketing()) {
            return $this->canAccess('reportes');
        }

        return $this->canAccessAny(['reportes', 'compras.existencias', 'compras']);
    }

    public function canViewTeamPublicidad(): bool
    {
        return $this->canAccess('marketing.publicidad_equipo');
    }

    public function hasAccessToSedeViews(): bool
    {
        return $this->canAccess('operacion');
    }

    public function requiresSede(): bool
    {
        return ! in_array($this->role, self::ROLES_WITHOUT_SEDE, true);
    }

    public function hasAccessToMovimientos(): bool
    {
        return $this->role === self::ROLE_ADMIN || $this->role === self::ROLE_GERENTE;
    }

    /**
     * Get the notifications for the user.
     */
    public function notifications()
    {
        return $this->hasMany(Notification::class, 'receiver_id')->orderBy('created_at', 'desc');
    }
}
